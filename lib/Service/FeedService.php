<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IPreview;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;

/**
 * Öffentlicher Feed gesendeter Posts für die Vereinswebsite (JSON, RSS und ein Einbettungs-Element).
 * Erreichbar nur mit dem geheimen Schlüssel des Kanals; Posts lassen sich einzeln ausnehmen.
 */
class FeedService {
	public const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

	public function __construct(
		private ChannelMapper $channelMapper,
		private LogEntryMapper $logMapper,
		private PostMapper $postMapper,
		private IRootFolder $rootFolder,
		private IPreview $preview,
		private IURLGenerator $url,
		private ISecureRandom $random,
	) {
	}

	public function settings(?Channel $channel): array {
		$raw = $channel?->option('feed');
		return (is_array($raw) ? $raw : []) + ['enabled' => false, 'token' => null, 'limit' => 20, 'media' => true];
	}

	/**
	 * Einstellungen aus der Oberfläche übernehmen; beim Einschalten entsteht ein Schlüssel.
	 */
	public function normalize(mixed $in, ?array $old): ?array {
		if (!is_array($in)) {
			return $old;
		}
		$old = is_array($old) ? $old : [];
		$token = (string)($old['token'] ?? '');
		if (!empty($in['regenerate']) || ($token === '' && !empty($in['enabled']))) {
			$token = $this->random->generate(24, ISecureRandom::CHAR_ALPHANUMERIC);
		}
		if (empty($in['enabled']) && $token === '') {
			return null;
		}
		return [
			'enabled' => !empty($in['enabled']),
			'token' => $token !== '' ? $token : null,
			'limit' => max(3, min(50, (int)($in['limit'] ?? $old['limit'] ?? 20))),
			'media' => array_key_exists('media', $in) ? (bool)$in['media'] : (bool)($old['media'] ?? true),
		];
	}

	public function byToken(string $token): ?Channel {
		if (!preg_match('/^[A-Za-z0-9]{24}$/', $token)) {
			return null;
		}
		foreach ($this->channelMapper->findAllChannels() as $channel) {
			$feed = $this->settings($channel);
			if (!empty($feed['enabled']) && is_string($feed['token']) && hash_equals($feed['token'], $token)) {
				return $channel;
			}
		}
		return null;
	}

	/** Adressen für die Oberfläche (Feed, RSS, Skript zum Einbetten). */
	public function urls(Channel $channel): ?array {
		$feed = $this->settings($channel);
		if (empty($feed['token'])) {
			return null;
		}
		return [
			'json' => $this->url->linkToRouteAbsolute('telegramplaner.public.feedJson', ['token' => $feed['token']]),
			'rss' => $this->url->linkToRouteAbsolute('telegramplaner.public.feedRss', ['token' => $feed['token']]),
			'script' => $this->url->linkToRouteAbsolute('telegramplaner.public.embed'),
		];
	}

	/**
	 * Einträge des Feeds, neueste zuerst.
	 *
	 * @return array<array{id:int,date:string,timestamp:int,title:string,html:string,text:string,image:?string,link:?string,topics:string[]}>
	 */
	public function items(Channel $channel, ?int $limit = null, ?string $topic = null): array {
		$feed = $this->settings($channel);
		$limit = max(1, min(50, $limit ?? (int)$feed['limit']));
		$posts = [];
		$out = [];
		$offset = 0;
		for ($page = 0; $page < 5 && count($out) < $limit; $page++) {
			$entries = $this->logMapper->findForChannels([(int)$channel->getId()], 60, $offset, null, LogEntry::STATUS_OK);
			if ($entries === []) {
				break;
			}
			$offset += count($entries);
			foreach ($entries as $e) {
				if (($e->getKind() ?? 'message') === 'poll' || trim((string)$e->getContent()) === '' && $e->getMediaFileId() === null) {
					continue;
				}
				$post = null;
				if ($e->getPostId() !== null) {
					if (!array_key_exists($e->getPostId(), $posts)) {
						try {
							$posts[$e->getPostId()] = $this->postMapper->findById((int)$e->getPostId());
						} catch (\Throwable) {
							$posts[$e->getPostId()] = null;
						}
					}
					$post = $posts[$e->getPostId()];
				}
				if ($post !== null && $post->option('noFeed')) {
					continue;
				}
				$topics = json_decode((string)$e->getTopics(), true) ?: [];
				if ($topic !== null && $topic !== '' && !in_array(mb_strtolower($topic), array_map('mb_strtolower', $topics), true)) {
					continue;
				}
				$out[] = $this->item($channel, $e, $post, (bool)$feed['media'], $topics);
				if (count($out) >= $limit) {
					break;
				}
			}
		}
		return $out;
	}

	private function item(Channel $channel, LogEntry $e, ?Post $post, bool $media, array $topics): array {
		$content = (string)$e->getContent();
		$isHtml = $post !== null ? $post->getParseMode() === 'HTML' : (bool)preg_match('#</(b|i|u|s|a|code|pre|blockquote|strong|em)>#i', $content);
		$image = null;
		if ($media && $e->getMediaFileId() !== null && $this->imageFile($e) !== null) {
			$image = $this->url->linkToRouteAbsolute('telegramplaner.public.feedImage', [
				'token' => $this->settings($channel)['token'], 'id' => $e->getId(),
			]);
		}
		return [
			'id' => (int)$e->getId(),
			'date' => date(DATE_ATOM, (int)$e->getSentAt()),
			'timestamp' => (int)$e->getSentAt(),
			'title' => (string)$e->getPostTitle(),
			'html' => self::webHtml($content, $isHtml),
			'text' => trim($isHtml ? TextTools::plain($content) : $content),
			'image' => $image,
			'link' => TextTools::messageLink($e->getChatId(), $e->getMessageId()),
			'topics' => array_values(array_map('strval', $topics)),
		];
	}

	/**
	 * Telegram-Text als sicheres HTML für Webseiten.
	 */
	public static function webHtml(string $content, bool $isHtml): string {
		if ($isHtml) {
			$html = TelegramHtml::sanitize($content);
			$html = preg_replace('#<tg-emoji[^>]*>(.*?)</tg-emoji>#su', '$1', $html) ?? $html;
			$html = str_replace(['<tg-spoiler>', '</tg-spoiler>', '<span class="tg-spoiler">', '<blockquote expandable>'],
				['<span class="spoiler">', '</span>', '<span class="spoiler">', '<blockquote>'], $html);
			$html = preg_replace('#<a href="([^"]*)">#', '<a href="$1" rel="noopener" target="_blank">', $html) ?? $html;
		} else {
			$html = htmlspecialchars($content, ENT_QUOTES, 'UTF-8');
			$html = preg_replace('#\bhttps?://[^\s<>"\']+#u', '<a href="$0" rel="noopener" target="_blank">$0</a>', $html) ?? $html;
		}
		// Zeilenumbrüche außerhalb von <pre>
		$html = trim($html, "\n");
		$parts = preg_split('#(<pre>.*?</pre>)#su', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
		foreach ($parts as $i => $part) {
			if (!str_starts_with($part, '<pre>')) {
				$parts[$i] = nl2br($part, false);
			}
		}
		return trim(implode('', $parts));
	}

	/** Bild eines Eintrags (nur Bilder, keine anderen Dateien). */
	public function imageFile(LogEntry $e): ?File {
		if ($e->getMediaFileId() === null || $e->getMediaOwner() === null) {
			return null;
		}
		try {
			$node = $this->rootFolder->getUserFolder((string)$e->getMediaOwner())->getFirstNodeById((int)$e->getMediaFileId());
		} catch (\Throwable) {
			return null;
		}
		if (!$node instanceof File || !in_array($node->getMimeType(), self::IMAGE_MIMES, true)) {
			return null;
		}
		return $node;
	}

	/**
	 * Bild für den Feed (verkleinert, wenn möglich).
	 *
	 * @return array{0:string,1:string}|null [Inhalt, MIME-Typ]
	 */
	public function image(Channel $channel, int $logId): ?array {
		try {
			$e = $this->logMapper->findById($logId);
		} catch (\Throwable) {
			return null;
		}
		if ((int)$e->getChannelId() !== (int)$channel->getId() || $e->getStatus() !== LogEntry::STATUS_OK) {
			return null;
		}
		if ($e->getPostId() !== null) {
			try {
				if ($this->postMapper->findById((int)$e->getPostId())->option('noFeed')) {
					return null;
				}
			} catch (\Throwable) {
			}
		}
		$file = $this->imageFile($e);
		if ($file === null) {
			return null;
		}
		try {
			$preview = $this->preview->getPreview($file, 1200, 1200, false);
			return [$preview->getContent(), $preview->getMimeType()];
		} catch (\Throwable) {
			if ($file->getSize() > 8 * 1024 * 1024) {
				return null;
			}
			return [$file->getContent(), $file->getMimeType()];
		}
	}

	/** Öffentlicher Link zum Kanal (nur bei öffentlichen Kanälen mit @name). */
	public static function channelLink(Channel $channel): ?string {
		$id = (string)$channel->getChatId();
		return str_starts_with($id, '@') ? 'https://t.me/' . substr($id, 1) : null;
	}

	public function rss(Channel $channel, array $items, string $self): string {
		$e = static fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
		$title = (string)($channel->getChatTitle() ?: $channel->getName());
		$link = self::channelLink($channel) ?? $self;
		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/">' . "\n"
			. '<channel>' . "\n"
			. '<title>' . $e($title) . '</title>' . "\n"
			. '<link>' . $e($link) . '</link>' . "\n"
			. '<description>' . $e('Beiträge aus dem Telegram-Kanal „' . $title . '“') . '</description>' . "\n"
			. '<language>de</language>' . "\n"
			. '<atom:link href="' . $e($self) . '" rel="self" type="application/rss+xml"/>' . "\n";
		foreach ($items as $it) {
			$headline = mb_substr(trim(strtok($it['text'] !== '' ? $it['text'] : $it['title'], "\n") ?: $it['title']), 0, 120);
			$body = ($it['image'] !== null ? '<p><img src="' . $e($it['image']) . '" alt=""/></p>' : '') . $it['html'];
			$xml .= '<item>' . "\n"
				. '<title>' . $e($headline) . '</title>' . "\n"
				. ($it['link'] !== null ? '<link>' . $e($it['link']) . '</link>' . "\n" : '')
				. '<guid isPermaLink="false">' . $e('tgp-' . $channel->getId() . '-' . $it['id']) . '</guid>' . "\n"
				. '<pubDate>' . $e(date(DATE_RSS, $it['timestamp'])) . '</pubDate>' . "\n"
				. '<description>' . $e(mb_substr($it['text'], 0, 400)) . '</description>' . "\n"
				. '<content:encoded><![CDATA[' . str_replace(']]>', ']]&gt;', $body) . ']]></content:encoded>' . "\n";
			foreach ($it['topics'] as $t) {
				$xml .= '<category>' . $e($t) . '</category>' . "\n";
			}
			$xml .= '</item>' . "\n";
		}
		return $xml . '</channel>' . "\n" . '</rss>' . "\n";
	}
}
