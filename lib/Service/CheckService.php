<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use OCP\Http\Client\IClientService;

/**
 * Prüfung vor dem Senden: unbekannte oder leere Platzhalter, tote Links, Tippfehler, Längen, Datei, Freigabe, Kanal.
 */
class CheckService {
	private const MAX_LINKS = 15;

	public function __construct(
		private SenderService $sender,
		private ChannelService $channels,
		private MediaService $media,
		private SettingsService $settings,
		private IClientService $clientService,
	) {
	}

	/**
	 * @return array{ok:bool,issues:array<array{level:string,type:string,message:string}>,occurrence:int,checkedAt:int}
	 */
	public function check(Post $post, int $occurrence, bool $checkLinks = true): array {
		$issues = [];
		$add = static function (string $level, string $type, string $message) use (&$issues): void {
			$issues[] = ['level' => $level, 'type' => $type, 'message' => $message];
		};

		$channel = null;
		if ($post->getChannelId() === null) {
			$add('error', 'channel', 'Es ist kein Kanal gewählt.');
		} else {
			try {
				$channel = $this->channels->getById($post->getChannelId());
				$health = $channel->getStateArray()['health'] ?? null;
				foreach ((array)($health['problems'] ?? []) as $p) {
					$add('error', 'channel', 'Kanal: ' . $p);
				}
			} catch (NotFoundException) {
				$add('error', 'channel', 'Der Kanal existiert nicht mehr.');
			}
		}

		try {
			$sel = $this->sender->selectBlocks($post, $occurrence);
		} catch (ValidationException $e) {
			$add('error', 'blocks', $e->getMessage());
			$sel = $this->sender->selectBlocks($post, $occurrence, true);
		}
		$html = $post->getParseMode() === 'HTML';
		$text = $this->sender->renderText($post, $occurrence, $post->getRunCount() + 1, $sel, $occurrence);
		$plain = $html ? TextTools::plain($text) : $text;

		// Platzhalter
		if (preg_match_all('/\{([a-z_0-9]+)(?::[^{}]{1,40})?\}/u', $plain, $m)) {
			foreach (array_unique($m[0]) as $token) {
				$add('error', 'placeholder', 'Der Platzhalter ' . $token . ' ist unbekannt oder hat keinen Wert (z. B. fehlender Ort oder Eintrag in der Wertetabelle).');
			}
		}
		if (preg_match_all('/\{[a-z_0-9]+(?::[^{}]{1,40})?\}/u', (string)$post->getContent(), $m)) {
			foreach (array_unique($m[0]) as $token) {
				if (str_starts_with($token, '{countdown')) {
					continue;
				}
				$probe = clone $post;
				$probe->setContent($token);
				$probe->setOptionsArray(array_diff_key($post->getOptionsArray(), ['footer' => 1, 'buttons' => 1]) + ['footer' => false]);
				$value = trim(TextTools::plain($this->sender->renderText($probe, $occurrence, $post->getRunCount() + 1, $sel, $occurrence)));
				if ($value === '' || $value === '–') {
					$add('warning', 'placeholder', 'Der Platzhalter ' . $token . ' ist für diesen Termin leer.');
				}
			}
		}

		// Länge und Datei
		$length = $text === '' ? 0 : $this->sender->textLength($post, $text);
		$hasMedia = $post->getMediaFileId() !== null || ($post->getMediaPath() ?? '') !== '' || ($sel->pool['file'] ?? null) !== null || $this->sender->verseImageEnabled($post);
		if ($post->option('kind') === 'poll') {
			if (mb_strlen($plain) > 300) {
				$add('warning', 'length', 'Die Frage ist länger als 300 Zeichen und wird gekürzt.');
			}
		} elseif ($length > SenderService::TEXT_LIMIT) {
			$add('error', 'length', sprintf('Der Text ist zu lang: %d von höchstens %d Zeichen.', $length, SenderService::TEXT_LIMIT));
		} elseif ($hasMedia && $length > SenderService::CAPTION_LIMIT) {
			$add('info', 'length', 'Der Text ist länger als 1024 Zeichen und wird als eigene Nachricht nach der Datei gesendet.');
		} elseif ($length === 0 && !$hasMedia) {
			$add('error', 'length', 'Der Post hat weder Text noch Datei.');
		}
		if ($post->getMediaFileId() !== null || ($post->getMediaPath() ?? '') !== '') {
			try {
				$file = $this->media->resolve($post->getMediaOwner() ?? $post->getUserId(), $post->getMediaFileId(), $post->getMediaPath());
				$this->media->plan($file, (string)$post->getMediaType());
			} catch (\Throwable $e) {
				$add('error', 'media', $e->getMessage());
			}
		}

		// Freigabe
		if ($channel !== null && $channel->getRequireApproval() && $post->getId() !== null && $post->getApproval() !== Post::APPROVED) {
			$add('warning', 'approval', 'Der Post ist noch nicht freigegeben und wird erst nach der Freigabe gesendet.');
		}

		// Links
		if ($checkLinks) {
			foreach ($this->links($text, $post, $channel) as $url) {
				$problem = $this->checkUrl($url);
				if ($problem !== null) {
					$add($problem[0], 'link', $problem[1] . ': ' . $url);
				}
			}
		}

		// Tippfehler
		foreach ($this->typos($plain) as $t) {
			$add('warning', 'typo', $t);
		}
		foreach ($this->languageTool($plain) as $t) {
			$add('warning', 'spelling', $t);
		}

		$errors = array_filter($issues, static fn ($i) => $i['level'] === 'error');
		return ['ok' => $errors === [], 'issues' => $issues, 'occurrence' => $occurrence, 'checkedAt' => time()];
	}

	/**
	 * @return string[]
	 */
	private function links(string $text, Post $post, ?Channel $channel): array {
		$urls = [];
		if (preg_match_all('/href="([^"]+)"/', $text, $m)) {
			foreach ($m[1] as $u) {
				$urls[] = html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			}
		}
		if (preg_match_all('#https?://[^\s<>"\']+#i', TextTools::plain($text), $m)) {
			foreach ($m[0] as $u) {
				$urls[] = rtrim($u, '.,;:!?)»“');
			}
		}
		foreach (($this->sender->replyMarkup($post, $channel)['inline_keyboard'] ?? []) as $row) {
			foreach ($row as $b) {
				$urls[] = (string)$b['url'];
			}
		}
		$urls = array_values(array_unique(array_filter($urls, static fn ($u) => preg_match('#^https?://#i', $u) && !preg_match('#^https?://t\.me/(c/|joinchat|\+)#i', $u))));
		return array_slice($urls, 0, self::MAX_LINKS);
	}

	/**
	 * @return array{0:string,1:string}|null
	 */
	private function checkUrl(string $url): ?array {
		$client = $this->clientService->newClient();
		$options = ['timeout' => 8, 'connect_timeout' => 6, 'http_errors' => false, 'allow_redirects' => ['max' => 5], 'headers' => ['User-Agent' => 'Mozilla/5.0 (Telegram-Planer Linkprüfung)']];
		try {
			$status = $client->head($url, $options)->getStatusCode();
			if ($status === 405 || $status === 403 || $status === 400) {
				$status = $client->get($url, $options + ['stream' => true])->getStatusCode();
			}
		} catch (\Throwable $e) {
			return ['error', 'Link nicht erreichbar'];
		}
		if ($status === 404 || $status === 410) {
			return ['error', 'Link führt ins Leere (Fehler ' . $status . ')'];
		}
		if ($status >= 500) {
			return ['warning', 'Die Seite meldet einen Serverfehler (' . $status . ')'];
		}
		if ($status === 401 || $status === 403) {
			return ['info', 'Die Seite ist nicht öffentlich (' . $status . ')'];
		}
		if ($status >= 400) {
			return ['warning', 'Die Seite antwortet mit Fehler ' . $status];
		}
		return null;
	}

	/**
	 * Einfache Prüfungen ohne Wörterbuch.
	 *
	 * @return string[]
	 */
	public function typos(string $text): array {
		$out = [];
		$withoutUrls = preg_replace('#https?://\S+#i', ' ', $text) ?? $text;
		if (preg_match_all('/(?<![\p{L}])(\p{L}{2,})\s+\1(?![\p{L}])/iu', $withoutUrls, $m)) {
			foreach (array_unique($m[0]) as $w) {
				$out[] = 'Doppeltes Wort: „' . $w . '“';
			}
		}
		if (preg_match('/\S*\p{L} +[,.;:!?](?=\s|$)/u', $withoutUrls, $m)) {
			$out[] = 'Leerzeichen vor einem Satzzeichen: „' . trim($m[0]) . '“';
		}
		if (preg_match('/\S*\p{Ll}{2,}[,;!?](?=\p{L})\S*/u', $withoutUrls, $m)) {
			$out[] = 'Fehlendes Leerzeichen nach einem Satzzeichen: „' . $m[0] . '“';
		}
		if (preg_match('/\S+ {2,}\S+/u', $withoutUrls, $m)) {
			$out[] = 'Doppelte Leerzeichen: „' . $m[0] . '“';
		}
		if (preg_match('/[!?]{3,}|\.{4,}/u', $withoutUrls, $m)) {
			$out[] = 'Mehrfache Satzzeichen: „' . $m[0] . '“';
		}
		$pairs = ['(' => ')', '[' => ']', '„' => '“'];
		foreach ($pairs as $open => $close) {
			if (substr_count($withoutUrls, $open) !== substr_count($withoutUrls, $close)) {
				$out[] = 'Nicht geschlossene Klammer oder Anführungszeichen: ' . $open . ' … ' . $close;
			}
		}
		return $out;
	}

	/**
	 * Rechtschreibung und Grammatik über einen LanguageTool-Server (optional, in der Verwaltung eingestellt).
	 *
	 * @return string[]
	 */
	private function languageTool(string $text): array {
		$base = $this->settings->getLanguageToolUrl();
		if ($base === '' || trim($text) === '') {
			return [];
		}
		try {
			$response = $this->clientService->newClient()->post($base . '/v2/check', [
				'timeout' => 15,
				'http_errors' => false,
				'form_params' => ['text' => mb_substr($text, 0, 6000), 'language' => 'de-DE'],
			]);
			$data = json_decode((string)$response->getBody(), true);
		} catch (\Throwable $e) {
			return ['Die Rechtschreibprüfung (LanguageTool) war nicht erreichbar.'];
		}
		$out = [];
		foreach (array_slice((array)($data['matches'] ?? []), 0, 15) as $match) {
			$ctx = (array)($match['context'] ?? []);
			$word = mb_substr((string)($ctx['text'] ?? ''), (int)($ctx['offset'] ?? 0), (int)($ctx['length'] ?? 0));
			$suggest = array_slice(array_map(static fn ($r) => $r['value'], (array)($match['replacements'] ?? [])), 0, 3);
			$out[] = ($word !== '' ? '„' . $word . '“: ' : '') . (string)($match['message'] ?? '')
				. ($suggest !== [] ? ' Vorschlag: ' . implode(', ', $suggest) : '');
		}
		return $out;
	}
}
