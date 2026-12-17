<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Schedule\CivilDate;
use OCP\Files\File;
use OCP\Files\IRootFolder;

/**
 * Jahresplanung per Tabelle: viele einmalige Posts aus einer CSV-Datei anlegen.
 */
class ImportService {
	private const MAX_ROWS = 1000;
	private const COLUMNS = [
		'datum' => ['datum', 'date', 'tag'],
		'uhrzeit' => ['uhrzeit', 'zeit', 'time', 'uhr'],
		'kanal' => ['kanal', 'channel'],
		'titel' => ['titel', 'title', 'name'],
		'text' => ['text', 'inhalt', 'nachricht', 'content'],
		'datei' => ['datei', 'bild', 'file', 'anhang'],
		'formatierung' => ['formatierung', 'html', 'format'],
		'stumm' => ['stumm', 'silent', 'leise'],
		'anpinnen' => ['anpinnen', 'pin', 'anheften'],
		'themen' => ['themen', 'thema', 'topics'],
		'aktiv' => ['aktiv', 'enabled'],
	];

	public function __construct(
		private PostService $posts,
		private ChannelService $channels,
		private SettingsService $settings,
		private IRootFolder $rootFolder,
	) {
	}

	public static function template(): string {
		$rows = [
			['Datum', 'Uhrzeit', 'Kanal', 'Titel', 'Text', 'Datei', 'Formatierung', 'Stumm', 'Anpinnen', 'Themen'],
			['04.12.2026', 'Sonnenuntergang-30', '', 'Schabbat-Gruß', "<b>Schabbat Schalom!</b>\nBeginn heute um {sonnenuntergang} Uhr.", '', 'ja', 'nein', 'nein', 'Schabbat'],
			['09.12.2026', '19:30', '', 'Gemeindeabend', 'Heute Abend Gemeindeabend. Thema: …', '/Telegram/Einladung.jpg', 'ja', 'nein', 'ja', 'Gemeinde'],
		];
		$out = fopen('php://temp', 'w+');
		fwrite($out, "\xEF\xBB\xBF");
		foreach ($rows as $r) {
			fputcsv($out, $r, ';');
		}
		rewind($out);
		$csv = (string)stream_get_contents($out);
		fclose($out);
		return $csv;
	}

	/**
	 * Tabelle lesen und prüfen; mit $commit werden die Posts angelegt.
	 *
	 * @throws ValidationException
	 */
	public function run(string $userId, array $input, bool $commit): array {
		$content = $this->content($userId, $input);
		$defaultChannel = isset($input['channelId']) && $input['channelId'] !== '' ? (int)$input['channelId'] : null;
		$channels = [];
		foreach ($this->channels->list($userId) as $c) {
			$channels[$c->getId()] = $c;
		}
		$byName = [];
		foreach ($channels as $c) {
			$byName[mb_strtolower($c->getName())] = $c->getId();
			$byName[mb_strtolower($c->getChatId())] = $c->getId();
		}
		$tz = $this->settings->getUserTimezone($userId);
		$rows = $this->parse($content);
		$out = [];
		$created = 0;
		foreach ($rows as $i => $row) {
			$line = $row['_line'];
			$errors = [];
			$data = null;
			try {
				$data = $this->toPost($row, $byName, $channels, $defaultChannel, $tz);
			} catch (ValidationException $e) {
				$errors[] = $e->getMessage();
			}
			$entry = [
				'line' => $line,
				'title' => (string)($row['titel'] ?? ''),
				'date' => (string)($row['datum'] ?? ''),
				'time' => (string)($row['uhrzeit'] ?? ''),
				'channel' => $data !== null ? $channels[$data['channelId']]->getName() : (string)($row['kanal'] ?? ''),
				'errors' => $errors,
				'postId' => null,
			];
			if ($data !== null && $commit) {
				try {
					$post = $this->posts->create($userId, $data);
					$entry['postId'] = $post->getId();
					$entry['title'] = $post->getTitle();
					$created++;
				} catch (ValidationException|NotFoundException $e) {
					$entry['errors'][] = $e->getMessage();
				}
			} elseif ($data !== null) {
				try {
					$this->posts->previewDraft($userId, $data);
				} catch (\Throwable $e) {
					$entry['errors'][] = $e->getMessage();
				}
			}
			$out[] = $entry;
		}
		return [
			'rows' => $out,
			'valid' => count(array_filter($out, static fn ($r) => $r['errors'] === [])),
			'created' => $created,
		];
	}

	/**
	 * @throws ValidationException
	 */
	private function content(string $userId, array $input): string {
		if (!empty($input['path'])) {
			try {
				$node = $this->rootFolder->getUserFolder($userId)->get(ltrim((string)$input['path'], '/'));
			} catch (\Throwable) {
				throw new ValidationException('Die Datei wurde nicht gefunden.');
			}
			if (!$node instanceof File || $node->getSize() > 5 * 1048576) {
				throw new ValidationException('Bitte eine CSV-Datei (höchstens 5 MB) wählen.');
			}
			return CollectionService::toUtf8((string)$node->getContent());
		}
		$content = (string)($input['content'] ?? '');
		if (trim($content) === '') {
			throw new ValidationException('Bitte eine Tabelle wählen.');
		}
		return CollectionService::toUtf8($content);
	}

	/**
	 * @return array<array<string,string>>
	 */
	private function parse(string $content): array {
		$content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
		$firstLine = strtok($content, "\n") ?: '';
		$sep = substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',';
		if (substr_count($firstLine, "\t") > substr_count($firstLine, $sep)) {
			$sep = "\t";
		}
		$stream = fopen('php://temp', 'w+');
		fwrite($stream, $content);
		rewind($stream);
		$header = null;
		$rows = [];
		$line = 0;
		while (($cells = fgetcsv($stream, 0, $sep, '"', '')) !== false) {
			$line++;
			if ($cells === [null] || implode('', $cells) === '') {
				continue;
			}
			if ($header === null) {
				$map = [];
				foreach ($cells as $i => $cell) {
					$key = mb_strtolower(trim((string)$cell));
					foreach (self::COLUMNS as $col => $names) {
						if (in_array($key, $names, true)) {
							$map[$i] = $col;
						}
					}
				}
				if (in_array('datum', $map, true) && in_array('text', $map, true)) {
					$header = $map;
					continue;
				}
				// ohne Überschrift: Datum; Uhrzeit; Titel; Text
				$header = [0 => 'datum', 1 => 'uhrzeit', 2 => 'titel', 3 => 'text'];
			}
			$row = ['_line' => $line];
			foreach ($header as $i => $col) {
				$row[$col] = trim((string)($cells[$i] ?? ''));
			}
			$rows[] = $row;
			if (count($rows) >= self::MAX_ROWS) {
				break;
			}
		}
		fclose($stream);
		return $rows;
	}

	/**
	 * @throws ValidationException
	 */
	private function toPost(array $row, array $byName, array $channels, ?int $defaultChannel, string $tz): array {
		$days = $this->date((string)($row['datum'] ?? ''));
		if ($days === null) {
			throw new ValidationException('Datum fehlt oder ist ungültig (TT.MM.JJJJ).');
		}
		$channelId = $defaultChannel;
		$name = mb_strtolower(trim((string)($row['kanal'] ?? '')));
		if ($name !== '') {
			$channelId = $byName[$name] ?? $byName['@' . ltrim($name, '@')] ?? null;
			if ($channelId === null) {
				throw new ValidationException('Unbekannter Kanal „' . $row['kanal'] . '“.');
			}
		}
		if ($channelId === null || !isset($channels[$channelId])) {
			throw new ValidationException('Bitte einen Kanal angeben (Spalte „Kanal“ oder Auswahl beim Import).');
		}
		$schedule = ['type' => 'once', 'timezone' => $tz, 'date' => CivilDate::format($days)] + $this->time((string)($row['uhrzeit'] ?? ''));
		$text = str_replace('\\n', "\n", (string)($row['text'] ?? ''));
		$data = [
			'channelId' => $channelId,
			'title' => (string)($row['titel'] ?? ''),
			'content' => $text,
			'parseMode' => $this->bool($row['formatierung'] ?? '', true) ? 'HTML' : 'plain',
			'silent' => $this->bool($row['stumm'] ?? '', false),
			'pin' => $this->bool($row['anpinnen'] ?? '', false),
			'enabled' => $this->bool($row['aktiv'] ?? '', true),
			'schedule' => $schedule,
		];
		if (($row['datei'] ?? '') !== '') {
			$data['mediaPath'] = '/' . ltrim((string)$row['datei'], '/');
		}
		if (($row['themen'] ?? '') !== '') {
			$data['options'] = ['topics' => array_map('trim', explode(',', (string)$row['themen']))];
		}
		return $data;
	}

	private function date(string $value): ?int {
		$value = trim($value);
		if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{2}|\d{4})$/', $value, $m)) {
			$y = (int)$m[3] < 100 ? 2000 + (int)$m[3] : (int)$m[3];
			return checkdate((int)$m[2], (int)$m[1], $y) ? CivilDate::toDays($y, (int)$m[2], (int)$m[1]) : null;
		}
		return CivilDate::parse($value);
	}

	/**
	 * @throws ValidationException
	 */
	private function time(string $value): array {
		$v = mb_strtolower(str_replace(' ', '', trim($value)));
		if ($v === '') {
			return ['timeMode' => 'fixed', 'time' => '09:00'];
		}
		if (preg_match('/^(\d{1,2})[:.](\d{2})(?:uhr)?$/', $v, $m) && (int)$m[1] < 24 && (int)$m[2] < 60) {
			return ['timeMode' => 'fixed', 'time' => sprintf('%02d:%02d', (int)$m[1], (int)$m[2])];
		}
		if (preg_match('/^(sonnenuntergang|sonnenaufgang)([+-]\d{1,3})?$/', $v, $m)) {
			return ['timeMode' => $m[1] === 'sonnenuntergang' ? 'sunset' : 'sunrise', 'offset' => (int)($m[2] ?? 0), 'time' => '09:00'];
		}
		throw new ValidationException('Uhrzeit „' . $value . '“ verstehe ich nicht (z. B. 19:30 oder Sonnenuntergang-30).');
	}

	private function bool(string $value, bool $default): bool {
		$v = mb_strtolower(trim($value));
		if ($v === '') {
			return $default;
		}
		return in_array($v, ['ja', 'j', 'x', '1', 'true', 'yes', 'wahr'], true);
	}
}
