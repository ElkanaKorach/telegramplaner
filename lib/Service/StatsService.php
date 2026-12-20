<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Schedule\ScheduleEngine;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Auswertung: Abonnenten je Tag, Reaktionen je Post, Klicks und die beste Sendezeit.
 *
 * Telegram liefert Bots keine Aufrufzahlen. Reaktionen kommen als Update (der Bot muss Administrator sein);
 * in Kanälen sind sie anonym, gespeichert werden nur Anzahlen je Emoji.
 */
class StatsService {
	/** Zeitblöcke für die beste Sendezeit (Stunden) */
	public const BLOCK_HOURS = 3;
	/** Reaktionen sammeln sich noch – erst ältere Posts zählen für die beste Sendezeit */
	private const SETTLE_SECONDS = 86400;

	/** @var array<string,int[]>|null */
	private ?array $chatIndex = null;

	public function __construct(
		private Store $store,
		private ChannelMapper $channelMapper,
		private ChannelService $channels,
		private LogEntryMapper $logMapper,
		private LinkService $links,
		private TelegramClient $telegram,
		private SettingsService $settings,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	// ---- Abonnenten -----------------------------------------------------------------

	/**
	 * Abonnenten einmal am Tag je Kanal abfragen.
	 *
	 * @return int abgefragte Kanäle
	 */
	public function recordMembers(bool $force = false): int {
		if ($this->config->getAppValue(Application::APP_ID, 'stats_since', '') === '') {
			$this->config->setAppValue(Application::APP_ID, 'stats_since', (string)time());
		}
		$count = 0;
		$done = [];
		foreach ($this->channelMapper->findAllChannels() as $channel) {
			$tz = new DateTimeZone($this->settings->getUserTimezone($channel->getUserId()));
			$day = CivilDate::daysOf(time(), $tz);
			if (!$force && $this->store->one('tgp_members', ['channel_id' => (int)$channel->getId(), 'day' => $day]) !== null) {
				continue;
			}
			try {
				$token = $this->channels->getToken($channel);
				$key = $token . '|' . $channel->getChatId();
				$members = $done[$key] ??= (int)$this->telegram->call($token, 'getChatMemberCount', ['chat_id' => $channel->getChatId()]);
			} catch (\Throwable $e) {
				$this->logger->info('Telegram-Planer: Abonnenten von „' . $channel->getName() . '“ nicht abrufbar: ' . $e->getMessage(), ['app' => Application::APP_ID]);
				continue;
			}
			$this->saveMembers((int)$channel->getId(), $day, $members);
			$count++;
		}
		return $count;
	}

	private function saveMembers(int $channelId, int $day, int $members): void {
		$row = $this->store->one('tgp_members', ['channel_id' => $channelId, 'day' => $day]);
		if ($row !== null) {
			$this->store->update('tgp_members', ['id' => (int)$row['id']], ['members' => $members, 'at' => time()]);
			return;
		}
		$this->store->insert('tgp_members', ['channel_id' => $channelId, 'day' => $day, 'members' => $members, 'at' => time()]);
	}

	// ---- Reaktionen -----------------------------------------------------------------

	/**
	 * Kanäle zu einem Telegram-Chat (numerische ID oder @name).
	 *
	 * @return int[]
	 */
	private function channelsForChat(array $chat): array {
		if ($this->chatIndex === null) {
			$this->chatIndex = [];
			foreach ($this->channelMapper->findAllChannels() as $c) {
				$id = (string)$c->getChatId();
				$this->chatIndex[strtolower($id)][] = (int)$c->getId();
				$numeric = (string)($c->getStateArray()['numericChatId'] ?? '');
				if ($numeric !== '' && $numeric !== $id) {
					$this->chatIndex[$numeric][] = (int)$c->getId();
				}
			}
		}
		$ids = $this->chatIndex[(string)($chat['id'] ?? '')] ?? [];
		$username = (string)($chat['username'] ?? '');
		if ($username !== '') {
			foreach ($this->chatIndex['@' . strtolower($username)] ?? [] as $cid) {
				$ids[] = $cid;
				// numerische ID merken, damit es auch nach einer Umbenennung passt
				if (isset($chat['id'])) {
					$this->channelMapper->mergeState($cid, ['numericChatId' => (string)$chat['id']]);
				}
			}
		}
		return array_values(array_unique($ids));
	}

	/** Update „message_reaction_count“ (anonyme Reaktionen, z. B. in Kanälen). */
	public function reactionCount(array $u): void {
		$counts = [];
		foreach ((array)($u['reactions'] ?? []) as $r) {
			$key = self::reactionKey((array)($r['type'] ?? []));
			$counts[$key] = ($counts[$key] ?? 0) + (int)($r['total_count'] ?? 0);
		}
		foreach ($this->channelsForChat((array)($u['chat'] ?? [])) as $channelId) {
			$this->saveReactions($channelId, (int)($u['message_id'] ?? 0), $counts);
		}
	}

	/** Update „message_reaction“ (Reaktion einer Person, z. B. in Gruppen): Änderung einrechnen. */
	public function reactionChange(array $u): void {
		foreach ($this->channelsForChat((array)($u['chat'] ?? [])) as $channelId) {
			$messageId = (int)($u['message_id'] ?? 0);
			$row = $this->store->one('tgp_reactions', ['channel_id' => $channelId, 'message_id' => $messageId]);
			$counts = $row !== null ? (json_decode((string)$row['counts'], true) ?: []) : [];
			foreach ((array)($u['old_reaction'] ?? []) as $r) {
				$key = self::reactionKey((array)$r);
				$counts[$key] = max(0, ($counts[$key] ?? 0) - 1);
			}
			foreach ((array)($u['new_reaction'] ?? []) as $r) {
				$key = self::reactionKey((array)$r);
				$counts[$key] = ($counts[$key] ?? 0) + 1;
			}
			$this->saveReactions($channelId, $messageId, $counts);
		}
	}

	private static function reactionKey(array $type): string {
		return match ($type['type'] ?? '') {
			'emoji' => mb_substr((string)($type['emoji'] ?? '?'), 0, 8),
			'paid' => '⭐',
			default => '✨',
		};
	}

	private function saveReactions(int $channelId, int $messageId, array $counts): void {
		if ($messageId < 1) {
			return;
		}
		$counts = array_filter($counts, static fn ($n) => $n > 0);
		arsort($counts);
		$total = array_sum($counts);
		$json = $counts === [] ? null : json_encode($counts, JSON_UNESCAPED_UNICODE);
		$row = $this->store->one('tgp_reactions', ['channel_id' => $channelId, 'message_id' => $messageId]);
		if ($row !== null) {
			$this->store->update('tgp_reactions', ['id' => (int)$row['id']], ['counts' => $json, 'total' => $total, 'updated_at' => time()]);
			return;
		}
		try {
			$this->store->insert('tgp_reactions', ['channel_id' => $channelId, 'message_id' => $messageId, 'counts' => $json, 'total' => $total, 'updated_at' => time()]);
		} catch (\Throwable) {
			$this->store->update('tgp_reactions', ['channel_id' => $channelId, 'message_id' => $messageId], ['counts' => $json, 'total' => $total, 'updated_at' => time()]);
		}
	}

	/**
	 * Reaktionen je Verlaufseintrag.
	 *
	 * @param LogEntry[] $entries
	 * @return array<int,array{total:int,counts:array<string,int>}>
	 */
	public function reactionsFor(int $channelId, array $entries): array {
		$byMessage = [];
		foreach ($entries as $e) {
			foreach ($this->messageIds($e) as $mid) {
				$byMessage[$mid] = (int)$e->getId();
			}
		}
		$out = [];
		foreach (array_chunk(array_keys($byMessage), 500) as $chunk) {
			foreach ($this->store->select('tgp_reactions', ['channel_id' => $channelId, 'message_id' => ['in', $chunk]]) as $row) {
				$logId = $byMessage[(int)$row['message_id']] ?? null;
				if ($logId === null) {
					continue;
				}
				$out[$logId] ??= ['total' => 0, 'counts' => []];
				$out[$logId]['total'] += (int)$row['total'];
				foreach ((json_decode((string)$row['counts'], true) ?: []) as $emoji => $n) {
					$out[$logId]['counts'][$emoji] = ($out[$logId]['counts'][$emoji] ?? 0) + (int)$n;
				}
			}
		}
		foreach ($out as &$r) {
			arsort($r['counts']);
		}
		return $out;
	}

	/** @return int[] */
	private function messageIds(LogEntry $e): array {
		$ids = json_decode((string)$e->getMessageIds(), true);
		$ids = is_array($ids) ? array_map('intval', $ids) : [];
		if ($e->getMessageId() !== null) {
			$ids[] = (int)$e->getMessageId();
		}
		return array_values(array_unique(array_filter($ids)));
	}

	// ---- Auswertung -----------------------------------------------------------------

	/**
	 * Alles für die Ansicht „Auswertung“.
	 */
	public function overview(Channel $channel, int $days): array {
		$days = max(7, min(730, $days));
		$tz = new DateTimeZone($this->settings->getUserTimezone($channel->getUserId()));
		$now = time();
		$from = $now - $days * 86400;
		$today = CivilDate::daysOf($now, $tz);
		$fromDay = $today - $days;
		$channelId = (int)$channel->getId();

		// Abonnenten
		$series = [];
		foreach ($this->store->select('tgp_members', ['channel_id' => $channelId, 'day' => ['>=', $fromDay]], ['day' => 'ASC']) as $r) {
			$series[] = ['date' => CivilDate::format((int)$r['day']), 'members' => (int)$r['members']];
		}
		$latest = $this->store->one('tgp_members', ['channel_id' => $channelId], ['day' => 'DESC']);
		$membersNow = $latest !== null ? (int)$latest['members'] : null;
		$membersDelta = count($series) >= 2 ? $series[count($series) - 1]['members'] - $series[0]['members'] : null;

		// Posts und Reaktionen
		$entries = $this->logMapper->findSent($channelId, $from, $now + 60);
		$reactions = $this->reactionsFor($channelId, $entries);
		$postIds = array_values(array_unique(array_filter(array_map(static fn (LogEntry $e) => $e->getPostId(), $entries))));
		$buttons = $this->links->byPosts($channelId, $postIds);

		$emojis = [];
		$total = 0;
		$items = [];
		foreach ($entries as $e) {
			$r = $reactions[(int)$e->getId()] ?? ['total' => 0, 'counts' => []];
			$total += $r['total'];
			foreach ($r['counts'] as $emoji => $n) {
				$emojis[$emoji] = ($emojis[$emoji] ?? 0) + $n;
			}
			$clicks = 0;
			foreach ($buttons[(int)$e->getPostId()] ?? [] as $b) {
				$clicks += $b['clicks'];
			}
			$items[] = [
				'logId' => (int)$e->getId(),
				'postId' => $e->getPostId(),
				'title' => (string)$e->getPostTitle(),
				'excerpt' => mb_substr(trim(TextTools::plain((string)$e->getContent())), 0, 160),
				'sentAt' => (int)$e->getSentAt(),
				'reactions' => $r['total'],
				'counts' => (object)$r['counts'],
				'clicks' => $clicks,
				'link' => TextTools::messageLink($e->getChatId(), $e->getMessageId()),
			];
		}
		arsort($emojis);
		$top = $items;
		usort($top, static fn ($a, $b) => [$b['reactions'], $b['clicks'], $b['sentAt']] <=> [$a['reactions'], $a['clicks'], $a['sentAt']]);
		$top = array_slice(array_values(array_filter($top, static fn ($i) => $i['reactions'] > 0 || $i['clicks'] > 0)), 0, 10);

		// Knöpfe mit den meisten Klicks
		$buttonList = [];
		foreach ($buttons as $postId => $list) {
			foreach ($list as $b) {
				if ($b['clicks'] > 0) {
					$buttonList[] = $b + ['postId' => $postId];
				}
			}
		}
		usort($buttonList, static fn ($a, $b) => $b['clicks'] <=> $a['clicks']);

		$best = $this->bestTimes($entries, $reactions, $tz, $now);
		$trackedSince = (int)$this->config->getAppValue(Application::APP_ID, 'stats_since', '0');

		return [
			'channelId' => $channelId,
			'days' => $days,
			'timezone' => $tz->getName(),
			'members' => [
				'now' => $membersNow,
				'delta' => $membersDelta,
				'series' => $series,
			],
			'posts' => count($entries),
			'reactions' => $total,
			'avgReactions' => count($entries) > 0 ? round($total / count($entries), 1) : null,
			'clicks' => $this->links->clicksBetween($channelId, $fromDay, $today),
			'clicksEnabled' => $this->links->enabled($channel),
			'emojis' => array_map(static fn ($e, $n) => ['emoji' => (string)$e, 'count' => $n], array_keys(array_slice($emojis, 0, 12, true)), array_slice($emojis, 0, 12, true)),
			'top' => $top,
			'buttons' => array_slice($buttonList, 0, 10),
			'heatmap' => $best['heatmap'],
			'best' => $best['best'],
			'provisional' => $best['provisional'],
			'sample' => $best['sample'],
			'trackedSince' => $trackedSince > 0 ? $trackedSince : null,
		];
	}

	/**
	 * Durchschnittliche Reaktionen je Post nach Wochentag und Tageszeit.
	 *
	 * @param LogEntry[] $entries
	 */
	public function bestTimes(array $entries, array $reactions, DateTimeZone $tz, int $now): array {
		$blocks = intdiv(24, self::BLOCK_HOURS);
		$cells = [];
		$sample = 0;
		foreach ($entries as $e) {
			if ((int)$e->getSentAt() > $now - self::SETTLE_SECONDS) {
				continue;
			}
			$dt = (new DateTimeImmutable('@' . (int)$e->getSentAt()))->setTimezone($tz);
			$wd = (int)$dt->format('N');
			$block = intdiv((int)$dt->format('G'), self::BLOCK_HOURS);
			$cells[$wd][$block] ??= ['posts' => 0, 'reactions' => 0];
			$cells[$wd][$block]['posts']++;
			$cells[$wd][$block]['reactions'] += $reactions[(int)$e->getId()]['total'] ?? 0;
			$sample++;
		}
		$heatmap = [];
		$ranked = [];
		for ($wd = 1; $wd <= 7; $wd++) {
			$row = [];
			for ($b = 0; $b < $blocks; $b++) {
				$c = $cells[$wd][$b] ?? null;
				$avg = $c !== null ? round($c['reactions'] / $c['posts'], 1) : null;
				$row[] = ['posts' => $c['posts'] ?? 0, 'avg' => $avg];
				if ($c !== null && $c['posts'] >= 2) {
					$ranked[] = ['weekday' => $wd, 'block' => $b, 'avg' => $avg, 'posts' => $c['posts'],
						'label' => self::slotLabel($wd, $b)];
				}
			}
			$heatmap[] = ['weekday' => $wd, 'label' => ScheduleEngine::WEEKDAYS_SHORT[$wd], 'cells' => $row];
		}
		usort($ranked, static fn ($a, $b) => [$b['avg'], $b['posts']] <=> [$a['avg'], $a['posts']]);
		$ranked = array_values(array_filter($ranked, static fn ($r) => $r['avg'] > 0));
		return [
			'heatmap' => $heatmap,
			'best' => array_slice($ranked, 0, 3),
			'provisional' => $sample < 20,
			'sample' => $sample,
		];
	}

	public static function slotLabel(int $weekday, int $block): string {
		$h = $block * self::BLOCK_HOURS;
		return ScheduleEngine::WEEKDAYS[$weekday] . ', ' . $h . '–' . ($h + self::BLOCK_HOURS) . ' Uhr';
	}

	/**
	 * Kurzer Hinweis für den Editor: beste Zeiten der letzten 180 Tage.
	 */
	public function bestHint(Channel $channel): array {
		$tz = new DateTimeZone($this->settings->getUserTimezone($channel->getUserId()));
		$now = time();
		$entries = $this->logMapper->findSent((int)$channel->getId(), $now - 180 * 86400, $now);
		$best = $this->bestTimes($entries, $this->reactionsFor((int)$channel->getId(), $entries), $tz, $now);
		return ['best' => $best['best'], 'provisional' => $best['provisional'], 'sample' => $best['sample']];
	}

	/**
	 * Kurzbericht der letzten sieben Tage für einen Kanal (Wochenbericht).
	 */
	public function week(Channel $channel, int $now): array {
		$from = $now - 7 * 86400;
		$channelId = (int)$channel->getId();
		$entries = $this->logMapper->findSent($channelId, $from, $now);
		$reactions = $this->reactionsFor($channelId, $entries);
		$top = null;
		$total = 0;
		foreach ($entries as $e) {
			$r = $reactions[(int)$e->getId()]['total'] ?? 0;
			$total += $r;
			if ($r > 0 && ($top === null || $r > $top['reactions'])) {
				$top = ['title' => (string)$e->getPostTitle(), 'reactions' => $r, 'counts' => $reactions[(int)$e->getId()]['counts'],
					'link' => TextTools::messageLink($e->getChatId(), $e->getMessageId())];
			}
		}
		$tz = new DateTimeZone($this->settings->getUserTimezone($channel->getUserId()));
		$today = CivilDate::daysOf($now, $tz);
		$latest = $this->store->one('tgp_members', ['channel_id' => $channelId], ['day' => 'DESC']);
		$before = $this->store->one('tgp_members', ['channel_id' => $channelId, 'day' => ['<=', $today - 7]], ['day' => 'DESC']);
		$problems = $this->logMapper->problemsSince([$channelId], $from);
		return [
			'posts' => count($entries),
			'reactions' => $total,
			'top' => $top,
			'members' => $latest !== null ? (int)$latest['members'] : null,
			'membersDelta' => $latest !== null && $before !== null ? (int)$latest['members'] - (int)$before['members'] : null,
			'clicks' => $this->links->clicksBetween($channelId, $today - 6, $today),
			'failed' => (int)($problems['error'] ?? 0),
			'missed' => (int)($problems['skipped'] ?? 0),
		];
	}

	public function deleteChannel(int $channelId): void {
		$this->store->delete('tgp_members', ['channel_id' => $channelId]);
		$this->store->delete('tgp_reactions', ['channel_id' => $channelId]);
	}
}
