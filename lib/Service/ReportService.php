<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Schedule\ScheduleEngine;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Wochenbericht: einmal in der Woche eine kurze Zusammenfassung je Kanal per Telegram und/oder in Nextcloud.
 */
class ReportService {
	public const MODES = ['off', 'telegram', 'nextcloud', 'both'];

	public function __construct(
		private ChannelService $channels,
		private StatsService $stats,
		private TelegramLinkService $links,
		private TelegramClient $telegram,
		private SettingsService $settings,
		private INotificationManager $notifications,
		private IURLGenerator $url,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	public function settingsFor(string $userId): array {
		$mode = $this->config->getUserValue($userId, Application::APP_ID, 'report', 'off');
		return [
			'mode' => in_array($mode, self::MODES, true) ? $mode : 'off',
			'weekday' => max(1, min(7, (int)$this->config->getUserValue($userId, Application::APP_ID, 'report_day', '7'))),
			'hour' => max(0, min(23, (int)$this->config->getUserValue($userId, Application::APP_ID, 'report_hour', '18'))),
		];
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function saveSettings(string $userId, array $in): void {
		$mode = (string)($in['mode'] ?? 'off');
		if (!in_array($mode, self::MODES, true)) {
			throw new \InvalidArgumentException('Unbekannte Art des Wochenberichts.');
		}
		$this->config->setUserValue($userId, Application::APP_ID, 'report', $mode);
		$this->config->setUserValue($userId, Application::APP_ID, 'report_day', (string)max(1, min(7, (int)($in['weekday'] ?? 7))));
		$this->config->setUserValue($userId, Application::APP_ID, 'report_hour', (string)max(0, min(23, (int)($in['hour'] ?? 18))));
	}

	/**
	 * Stündlich: fällige Berichte senden (höchstens einmal je Woche und Person).
	 */
	public function runDue(int $now): int {
		$sent = 0;
		$users = [];
		foreach (['telegram', 'nextcloud', 'both'] as $mode) {
			foreach ($this->config->getUsersForUserValue(Application::APP_ID, 'report', $mode) as $uid) {
				$users[(string)$uid] = true;
			}
		}
		foreach (array_keys($users) as $uid) {
			$cfg = $this->settingsFor($uid);
			$local = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone($this->settings->getUserTimezone($uid)));
			if ((int)$local->format('N') !== $cfg['weekday'] || (int)$local->format('G') < $cfg['hour']) {
				continue;
			}
			$week = $local->format('o-W');
			if ($this->config->getUserValue($uid, Application::APP_ID, 'report_last', '') === $week) {
				continue;
			}
			$this->config->setUserValue($uid, Application::APP_ID, 'report_last', $week);
			try {
				if ($this->send($uid, $cfg['mode'], $now)) {
					$sent++;
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Wochenbericht für ' . $uid . ' fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		return $sent;
	}

	/**
	 * Bericht zusammenstellen und zustellen.
	 *
	 * @return bool ob etwas zugestellt wurde
	 */
	public function send(string $userId, string $mode, int $now): bool {
		$report = $this->build($userId, $now);
		if ($report['channels'] === []) {
			return false;
		}
		$delivered = false;
		if ($mode === 'telegram' || $mode === 'both') {
			$delivered = $this->toTelegram($userId, $this->telegramText($report)) || $delivered;
		}
		if ($mode === 'nextcloud' || $mode === 'both' || !$delivered) {
			try {
				$n = $this->notifications->createNotification();
				$n->setApp(Application::APP_ID)
					->setUser($userId)
					->setDateTime(new \DateTime('@' . $now))
					->setObject('report', $report['week'])
					->setSubject('weekly_report', ['summary' => $report['summary'], 'range' => $report['range']]);
				$this->notifications->notify($n);
				$delivered = true;
			} catch (\Throwable $e) {
				$this->logger->info('Telegram-Planer: Wochenbericht nicht als Hinweis gespeichert: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		return $delivered;
	}

	public function build(string $userId, int $now): array {
		$tz = new DateTimeZone($this->settings->getUserTimezone($userId));
		$end = (new DateTimeImmutable('@' . $now))->setTimezone($tz);
		$start = $end->modify('-6 days');
		$range = $start->format('j.') . ($start->format('n') !== $end->format('n') ? ' ' . ScheduleEngine::MONTHS[(int)$start->format('n')] : '')
			. ' bis ' . $end->format('j.') . ' ' . ScheduleEngine::MONTHS[(int)$end->format('n')];
		$channels = [];
		$posts = 0;
		$reactions = 0;
		$members = 0;
		foreach ($this->channels->list($userId) as $channel) {
			$w = $this->stats->week($channel, $now);
			$channels[] = ['name' => $channel->getName()] + $w;
			$posts += $w['posts'];
			$reactions += $w['reactions'];
			$members += (int)($w['membersDelta'] ?? 0);
		}
		$summary = $posts . ($posts === 1 ? ' Post' : ' Posts') . ' gesendet, ' . $reactions . ' Reaktionen'
			. ($members !== 0 ? ', ' . ($members > 0 ? '+' : '') . $members . ' Abonnenten' : '');
		return ['week' => $end->format('o-W'), 'range' => $range, 'channels' => $channels, 'summary' => $summary];
	}

	public function telegramText(array $report): string {
		$e = static fn ($v) => TelegramHtml::escape((string)$v);
		$num = static fn (int $n) => number_format($n, 0, ',', '.');
		$lines = ['📊 <b>Wochenbericht</b> – ' . $e($report['range'])];
		foreach ($report['channels'] as $c) {
			$lines[] = '';
			$lines[] = '<b>' . $e($c['name']) . '</b>';
			if ($c['members'] !== null) {
				$delta = $c['membersDelta'];
				$lines[] = '👥 ' . $num($c['members']) . ' Abonnenten' . ($delta !== null && $delta !== 0 ? ' (' . ($delta > 0 ? '+' : '') . $delta . ')' : '');
			}
			$parts = ['📨 ' . $c['posts'] . ($c['posts'] === 1 ? ' Post' : ' Posts'), '💬 ' . $num($c['reactions']) . ' Reaktionen'];
			if ($c['clicks'] > 0) {
				$parts[] = '🔗 ' . $num($c['clicks']) . ' Klicks';
			}
			$lines[] = implode(' · ', $parts);
			if ($c['top'] !== null) {
				$emoji = implode(' ', array_map(static fn ($k, $n) => $k . ' ' . $n, array_keys(array_slice($c['top']['counts'], 0, 3, true)), array_slice($c['top']['counts'], 0, 3, true)));
				$title = $c['top']['link'] !== null
					? '<a href="' . htmlspecialchars($c['top']['link'], ENT_QUOTES, 'UTF-8') . '">' . $e($c['top']['title']) . '</a>'
					: '„' . $e($c['top']['title']) . '“';
				$lines[] = '🏆 ' . $title . ' – ' . $c['top']['reactions'] . ' Reaktionen' . ($emoji !== '' ? ' (' . $e($emoji) . ')' : '');
			}
			if ($c['failed'] > 0 || $c['missed'] > 0) {
				$p = [];
				if ($c['failed'] > 0) {
					$p[] = $c['failed'] . ' fehlgeschlagen';
				}
				if ($c['missed'] > 0) {
					$p[] = $c['missed'] . ' verpasst';
				}
				$lines[] = '⚠️ ' . implode(', ', $p);
			}
		}
		$lines[] = '';
		$lines[] = '<a href="' . htmlspecialchars($this->url->linkToRouteAbsolute('telegramplaner.page.indexview', ['view' => 'stats']), ENT_QUOTES, 'UTF-8') . '">Auswertung öffnen</a>';
		return implode("\n", $lines);
	}

	private function toTelegram(string $userId, string $html): bool {
		$channelIds = array_map(static fn ($c) => (int)$c->getId(), $this->channels->list($userId));
		foreach ($this->links->bots($channelIds) as $botId => $bot) {
			$chat = $this->links->chatsFor([$userId], (string)$botId)[$userId] ?? null;
			if ($chat === null) {
				continue;
			}
			try {
				$this->telegram->call($bot['token'], 'sendMessage', [
					'chat_id' => $chat,
					'text' => $html,
					'parse_mode' => 'HTML',
					'link_preview_options' => ['is_disabled' => true],
				]);
				return true;
			} catch (\Throwable $e) {
				$this->logger->info('Telegram-Planer: Wochenbericht per Telegram nicht zugestellt: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		return false;
	}
}
