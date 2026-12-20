<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;

/**
 * Klicks auf Knöpfe zählen: Links unter Posts führen über eine kurze Weiterleitung der Nextcloud.
 * Gespeichert wird nur die Zahl der Klicks je Knopf und Tag – nichts über die Person.
 */
class LinkService {
	private const TABLE = 'tgp_links';
	private const ROUTE = 'telegramplaner.public.click';
	private const TOKEN_MARK = 'TPTOKEN';

	public function __construct(
		private Store $store,
		private ISecureRandom $random,
		private IURLGenerator $url,
	) {
	}

	public function enabled(?Channel $channel): bool {
		$opt = $channel?->option('clicks');
		return is_array($opt) && !empty($opt['enabled']);
	}

	/**
	 * Adresse der Weiterleitung, so wie sie beim Einschalten im Browser aufgerufen wurde
	 * (im Hintergrundjob kennt Nextcloud die eigene Adresse sonst nur aus overwrite.cli.url).
	 */
	public function currentBase(): string {
		return $this->url->linkToRouteAbsolute(self::ROUTE, ['token' => self::TOKEN_MARK]);
	}

	public static function validBase(string $base): bool {
		return str_contains($base, self::TOKEN_MARK) && (bool)preg_match('#^https?://[^\s/]+/\S*$#', $base);
	}

	/** Link eines Knopfes durch die Weiterleitung ersetzen (nur http/https). */
	public function wrap(Channel $channel, ?Post $post, string $url, string $label): string {
		if (!preg_match('#^https?://#i', $url) || !$this->enabled($channel)) {
			return $url;
		}
		$base = (string)($channel->option('clicks')['base'] ?? '');
		if (!self::validBase($base)) {
			$base = $this->currentBase();
		}
		$prefix = explode(self::TOKEN_MARK, $base)[0];
		if (str_starts_with($url, $prefix)) {
			return $url;
		}
		$token = $this->tokenFor((int)$channel->getId(), $post?->getId(), $url, $label);
		return str_replace(self::TOKEN_MARK, $token, $base);
	}

	private function tokenFor(int $channelId, ?int $postId, string $url, string $label): string {
		$where = ['channel_id' => $channelId, 'post_id' => $postId];
		foreach ($this->store->select(self::TABLE, $where, ['id' => 'ASC'], 200) as $row) {
			if ((string)$row['url'] === $url) {
				if ((string)$row['label'] !== mb_substr($label, 0, 100)) {
					$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['label' => mb_substr($label, 0, 100)]);
				}
				return (string)$row['token'];
			}
		}
		$token = $this->random->generate(16, ISecureRandom::CHAR_ALPHANUMERIC);
		$this->store->insert(self::TABLE, [
			'token' => $token,
			'channel_id' => $channelId,
			'post_id' => $postId,
			'url' => mb_substr($url, 0, 2000),
			'label' => mb_substr($label, 0, 100),
			'clicks' => 0,
			'created_at' => time(),
		]);
		return $token;
	}

	/**
	 * Klick zählen und Ziel liefern.
	 */
	public function click(string $token, bool $count, ?\DateTimeZone $tz = null): ?string {
		if (!preg_match('/^[A-Za-z0-9]{16}$/', $token)) {
			return null;
		}
		$row = $this->store->one(self::TABLE, ['token' => $token]);
		if ($row === null) {
			return null;
		}
		if ($count) {
			$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['clicks' => (int)$row['clicks'] + 1, 'last_at' => time()]);
			$day = CivilDate::daysOf(time(), $tz ?? new \DateTimeZone('UTC'));
			$existing = $this->store->one('tgp_link_days', ['link_id' => (int)$row['id'], 'day' => $day]);
			if ($existing === null) {
				try {
					$this->store->insert('tgp_link_days', ['link_id' => (int)$row['id'], 'day' => $day, 'clicks' => 1]);
				} catch (\Throwable) {
					// gleichzeitiger Klick hat die Zeile eben angelegt
					$existing = $this->store->one('tgp_link_days', ['link_id' => (int)$row['id'], 'day' => $day]);
				}
			}
			if ($existing !== null) {
				$this->store->update('tgp_link_days', ['id' => (int)$existing['id']], ['clicks' => (int)$existing['clicks'] + 1]);
			}
		}
		return (string)$row['url'];
	}

	/**
	 * Knöpfe mit Klicks je Post.
	 *
	 * @param int[] $postIds
	 * @return array<int,array<array{label:string,url:string,clicks:int}>>
	 */
	public function byPosts(int $channelId, array $postIds): array {
		if ($postIds === []) {
			return [];
		}
		$out = [];
		foreach ($this->store->select(self::TABLE, ['channel_id' => $channelId, 'post_id' => ['in', array_values(array_unique($postIds))]]) as $row) {
			$out[(int)$row['post_id']][] = ['label' => (string)$row['label'], 'url' => (string)$row['url'], 'clicks' => (int)$row['clicks']];
		}
		return $out;
	}

	/** Klicks eines Kanals in einem Zeitraum (Tagesnummern, einschließlich). */
	public function clicksBetween(int $channelId, int $fromDay, int $toDay): int {
		$ids = array_map(static fn ($r) => (int)$r['id'], $this->store->select(self::TABLE, ['channel_id' => $channelId], [], null, null, ['id']));
		if ($ids === []) {
			return 0;
		}
		$sum = 0;
		foreach (array_chunk($ids, 500) as $chunk) {
			foreach ($this->store->select('tgp_link_days', ['link_id' => ['in', $chunk], 'day' => ['>=', $fromDay]]) as $r) {
				if ((int)$r['day'] <= $toDay) {
					$sum += (int)$r['clicks'];
				}
			}
		}
		return $sum;
	}

	public function deleteChannel(int $channelId): void {
		$ids = array_map(static fn ($r) => (int)$r['id'], $this->store->select(self::TABLE, ['channel_id' => $channelId], [], null, null, ['id']));
		foreach (array_chunk($ids, 500) as $chunk) {
			$this->store->delete('tgp_link_days', ['link_id' => ['in', $chunk]]);
		}
		$this->store->delete(self::TABLE, ['channel_id' => $channelId]);
	}
}
