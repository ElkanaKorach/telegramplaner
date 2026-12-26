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
use OCA\TelegramPlaner\Telegram\TelegramException;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use Psr\Log\LoggerInterface;

/**
 * Livestreams: Wird in Telegram ein Livestream geplant (oder hier von Hand angelegt), postet der Planer
 * eine Countdown-Nachricht, die bis zum Beginn mitzählt, erinnert kurz vorher, meldet „Jetzt live“
 * und räumt danach auf.
 *
 * Telegram erlaubt Bots nicht, selbst einen Livestream anzulegen. Der Bot sieht aber die Systemnachrichten
 * „Livestream geplant / gestartet / beendet“, wenn er Administrator im Kanal ist.
 *
 * Status: planned → live → ended; außerdem cancelled (abgesagt) und expired (nie gestartet).
 */
class LivestreamService {
	public const TABLE = 'tgp_streams';
	public const KEYS = ['countdown', 'day', 'soon', 'live', 'end'];

	public const DEFAULTS = [
		'enabled' => false,
		'title' => 'Livestream',
		'countdown' => true,
		'countdownDays' => 0,
		'pin' => true,
		'day' => false,
		'dayTime' => '18:00',
		'soon' => true,
		'soonMinutes' => 10,
		'live' => true,
		'spontaneous' => true,
		'end' => true,
		'cleanup' => true,
		'texts' => [],
	];

	public const TEXTS = [
		'countdown' => "🔴 <b>{titel}</b>\n📅 {beginn}\n⏳ {countdown}",
		'day' => "📅 <b>Morgen um {uhrzeit} Uhr:</b> {titel}\nLive hier im Kanal.",
		'soon' => "⏰ <b>In {minuten} Minuten geht’s los:</b> {titel}",
		'live' => "🔴 <b>Jetzt live: {titel}</b>\nSchalte ein – wir sind gerade auf Sendung.",
		'end' => "✅ <b>{titel}</b> ist beendet ({dauer}).\nDanke fürs Dabeisein!",
	];

	/** Ohne Startsignal aus Telegram gilt ein Livestream so lange nach dem Termin als ausgefallen */
	private const EXPIRE_AFTER = 4 * 3600;

	public function __construct(
		private Store $store,
		private ChannelMapper $channelMapper,
		private ChannelService $channels,
		private StatsService $stats,
		private TelegramClient $telegram,
		private LogEntryMapper $log,
		private SettingsService $settings,
		private AccessService $access,
		private LoggerInterface $logger,
	) {
	}

	// ---- Einstellungen -------------------------------------------------------------

	public function settings(?Channel $channel): array {
		$raw = $channel?->option('livestream');
		$s = (is_array($raw) ? $raw : []) + self::DEFAULTS;
		$s['texts'] = is_array($s['texts']) ? $s['texts'] : [];
		return $s;
	}

	/**
	 * Einstellungen aus der Oberfläche prüfen.
	 *
	 * @throws ValidationException
	 */
	public static function normalize(mixed $in): ?array {
		if (!is_array($in)) {
			return null;
		}
		$time = (string)($in['dayTime'] ?? '18:00');
		if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time)) {
			throw new ValidationException('Bitte eine gültige Uhrzeit für die Erinnerung am Vortag angeben.');
		}
		$texts = [];
		foreach (self::KEYS as $key) {
			$t = trim((string)($in['texts'][$key] ?? ''));
			if ($t !== '' && $t !== self::TEXTS[$key]) {
				$texts[$key] = mb_substr(TelegramHtml::sanitize($t), 0, 1500);
			}
		}
		$title = trim((string)($in['title'] ?? 'Livestream'));
		return [
			'enabled' => !empty($in['enabled']),
			'title' => mb_substr($title !== '' ? $title : 'Livestream', 0, 120),
			'countdown' => !empty($in['countdown']),
			'countdownDays' => max(0, min(30, (int)($in['countdownDays'] ?? 0))),
			'pin' => !empty($in['pin']),
			'day' => !empty($in['day']),
			'dayTime' => $time,
			'soon' => !empty($in['soon']),
			'soonMinutes' => max(1, min(180, (int)($in['soonMinutes'] ?? 10))),
			'live' => !empty($in['live']),
			'spontaneous' => !empty($in['spontaneous']),
			'end' => !empty($in['end']),
			'cleanup' => !empty($in['cleanup']),
			'texts' => $texts,
		];
	}

	private function text(array $cfg, string $key): string {
		$t = (string)($cfg['texts'][$key] ?? '');
		return $t !== '' ? $t : self::TEXTS[$key];
	}

	private function tz(Channel $channel): DateTimeZone {
		return new DateTimeZone($this->settings->getUserTimezone($channel->getUserId()));
	}

	/** Link zum Livestream eines öffentlichen Kanals (öffnet ihn in Telegram). */
	public static function telegramLink(Channel $channel): ?string {
		$id = (string)$channel->getChatId();
		return str_starts_with($id, '@') ? 'https://t.me/' . substr($id, 1) . '?livestream' : null;
	}

	// ---- Signale aus Telegram ------------------------------------------------------

	/**
	 * Systemnachricht aus einem Kanal oder einer Gruppe auswerten.
	 *
	 * @return bool ob es eine Livestream-Nachricht war
	 */
	public function fromTelegram(array $msg): bool {
		$scheduled = $msg['video_chat_scheduled'] ?? null;
		$started = array_key_exists('video_chat_started', $msg);
		$ended = $msg['video_chat_ended'] ?? null;
		if ($scheduled === null && !$started && $ended === null) {
			return false;
		}
		$now = time();
		foreach ($this->stats->channelsForChat((array)($msg['chat'] ?? [])) as $channelId) {
			try {
				$channel = $this->channels->getById($channelId);
			} catch (\Throwable) {
				continue;
			}
			$cfg = $this->settings($channel);
			if (empty($cfg['enabled'])) {
				continue;
			}
			try {
				if (is_array($scheduled)) {
					$this->scheduled($channel, $cfg, (int)($scheduled['start_date'] ?? 0), $now);
				} elseif ($started) {
					$this->started($channel, $cfg, $now);
				} elseif (is_array($ended)) {
					$this->endedFromTelegram($channel, $cfg, (int)($ended['duration'] ?? 0), $now);
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Livestream in „' . $channel->getName() . '“: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
		return true;
	}

	private function openStream(int $channelId, string $source): ?array {
		return $this->store->one(self::TABLE, ['channel_id' => $channelId, 'source' => $source, 'status' => ['in', ['planned', 'live']]], ['starts_at' => 'ASC']);
	}

	private function scheduled(Channel $channel, array $cfg, int $startsAt, int $now): void {
		if ($startsAt < $now - 3600) {
			return;
		}
		$row = $this->openStream((int)$channel->getId(), 'telegram');
		if ($row !== null && $row['status'] === 'planned') {
			// neu geplant: Zeit übernehmen, Erinnerungen neu berechnen
			$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['starts_at' => $startsAt, 'updated_at' => $now]);
			$this->tickStream($channel, $cfg, $this->row((int)$row['id']), $now);
			return;
		}
		$id = $this->store->insert(self::TABLE, [
			'channel_id' => (int)$channel->getId(),
			'source' => 'telegram',
			'title' => (string)$cfg['title'],
			'starts_at' => $startsAt,
			'duration' => 90,
			'link' => self::telegramLink($channel),
			'status' => 'planned',
			'created_at' => $now,
			'updated_at' => $now,
		]);
		$this->tickStream($channel, $cfg, $this->row($id), $now);
	}

	private function started(Channel $channel, array $cfg, int $now): void {
		$row = $this->openStream((int)$channel->getId(), 'telegram');
		if ($row === null) {
			if (empty($cfg['spontaneous'])) {
				return;
			}
			// spontan gestartet, ohne vorherige Planung
			$id = $this->store->insert(self::TABLE, [
				'channel_id' => (int)$channel->getId(),
				'source' => 'telegram',
				'title' => (string)$cfg['title'],
				'starts_at' => $now,
				'duration' => 90,
				'link' => self::telegramLink($channel),
				'status' => 'planned',
				'created_at' => $now,
				'updated_at' => $now,
			]);
			$row = $this->row($id);
		}
		$this->goLive($channel, $cfg, $row, $now);
	}

	private function endedFromTelegram(Channel $channel, array $cfg, int $duration, int $now): void {
		$row = $this->openStream((int)$channel->getId(), 'telegram');
		if ($row === null) {
			return;
		}
		if ($row['status'] === 'planned') {
			// geplanter Livestream wurde gelöscht, ohne zu starten
			$this->cancel($channel, $row, $now);
			return;
		}
		$this->finish($channel, $cfg, $row, $now, $duration > 0 ? $duration : null);
	}

	// ---- Ablauf --------------------------------------------------------------------

	/**
	 * Jede Minute: Countdown posten und weiterzählen, Erinnerungen, Start und Ende von Hand angelegter Livestreams.
	 */
	public function tick(int $now): int {
		$done = 0;
		foreach ($this->store->select(self::TABLE, ['status' => ['in', ['planned', 'live']]], ['starts_at' => 'ASC'], 200) as $row) {
			try {
				$channel = $this->channels->getById((int)$row['channel_id']);
			} catch (\Throwable) {
				continue;
			}
			try {
				$done += $this->tickStream($channel, $this->settings($channel), $row, $now);
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Livestream „' . $row['title'] . '“: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
		return $done;
	}

	private function tickStream(Channel $channel, array $cfg, array $row, int $now): int {
		$id = (int)$row['id'];
		$start = (int)$row['starts_at'];
		$msgs = $this->messages($row);
		$actions = 0;

		if ($row['status'] === 'planned') {
			if ($row['source'] === 'manual' && $now >= $start) {
				$this->goLive($channel, $cfg, $row, $now);
				return 1;
			}
			if ($row['source'] === 'telegram' && $now > $start + self::EXPIRE_AFTER) {
				$this->expire($channel, $cfg, $row, $now);
				return 1;
			}
			// Countdown posten
			if (!empty($cfg['countdown']) && !isset($msgs['countdown']) && $this->countdownDue($cfg, $start, $now)) {
				$this->postCountdown($channel, $cfg, $row, $now);
				$actions++;
			} elseif (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
				$actions += $this->refreshCountdown($channel, $cfg, $row, $now) ? 1 : 0;
			}
			$msgs = $this->messages($this->row($id));
			// Erinnerung am Vortag
			if (!empty($cfg['day']) && !isset($msgs['day'])) {
				$at = $this->dayBefore($channel, $cfg, $start);
				if ($now >= $at && $now < $at + 3 * 3600 && $now < $start) {
					$this->postReminder($channel, $cfg, $row, 'day', $now);
					$actions++;
				}
			}
			// Erinnerung kurz vorher
			if (!empty($cfg['soon']) && !isset($msgs['soon'])) {
				$at = $start - (int)$cfg['soonMinutes'] * 60;
				if ($now >= $at && $now < $start - 60) {
					$this->postReminder($channel, $cfg, $row, 'soon', $now);
					$actions++;
				}
			}
			return $actions;
		}

		// live
		if ($row['source'] === 'manual' && $now >= (int)$row['started_at'] + (int)$row['duration'] * 60) {
			$this->finish($channel, $cfg, $row, $now, (int)$row['duration'] * 60);
			return 1;
		}
		if ($row['source'] === 'telegram' && $now > (int)$row['started_at'] + 12 * 3600) {
			// Endesignal nicht angekommen
			$this->finish($channel, $cfg, $row, $now, null);
			return 1;
		}
		return 0;
	}

	/** 0 Tage = sofort, sobald der Livestream bekannt ist */
	private function countdownDue(array $cfg, int $start, int $now): bool {
		$days = (int)$cfg['countdownDays'];
		return $days === 0 || $now >= $start - $days * 86400;
	}

	private function dayBefore(Channel $channel, array $cfg, int $start): int {
		$tz = $this->tz($channel);
		[$h, $m] = array_map('intval', explode(':', (string)$cfg['dayTime']));
		return CivilDate::localTimestamp(CivilDate::daysOf($start, $tz) - 1, $h, $m, $tz);
	}

	public function goLive(Channel $channel, array $cfg, array $row, int $now): void {
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['status' => 'live', 'started_at' => $now, 'updated_at' => $now]);
		$row = $this->row((int)$row['id']);
		$msgs = $this->messages($row);
		if (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
			$this->refreshCountdown($channel, $cfg, $row, $now);
		}
		if (!empty($cfg['live']) && !isset($msgs['live'])) {
			$this->postReminder($channel, $cfg, $row, 'live', $now);
		}
		// Erinnerungen sind jetzt überholt
		if (!empty($cfg['cleanup'])) {
			$this->deleteMessages($channel, $row, ['day', 'soon']);
		}
	}

	public function finish(Channel $channel, array $cfg, array $row, int $now, ?int $duration): void {
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], [
			'status' => 'ended',
			'ended_at' => $now,
			'duration' => $duration !== null ? max(1, (int)round($duration / 60)) : (int)$row['duration'],
			'started_at' => $row['started_at'] ?? $now,
			'updated_at' => $now,
		]);
		$row = $this->row((int)$row['id']);
		$msgs = $this->messages($row);
		if (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
			if (!empty($cfg['end'])) {
				$this->refreshCountdown($channel, $cfg, $row, $now);
			}
			$this->unpin($channel, (int)$msgs['countdown']['id']);
		}
		if (!empty($cfg['cleanup'])) {
			$this->deleteMessages($channel, $row, ['day', 'soon', 'live']);
		}
	}

	public function cancel(Channel $channel, array $row, int $now): void {
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['status' => 'cancelled', 'ended_at' => $now, 'updated_at' => $now]);
		$row = $this->row((int)$row['id']);
		$msgs = $this->messages($row);
		$cfg = $this->settings($channel);
		if (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
			$this->refreshCountdown($channel, $cfg, $row, $now);
			$this->unpin($channel, (int)$msgs['countdown']['id']);
		}
		$this->deleteMessages($channel, $row, ['day', 'soon', 'live']);
	}

	private function expire(Channel $channel, array $cfg, array $row, int $now): void {
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['status' => 'expired', 'updated_at' => $now]);
		$row = $this->row((int)$row['id']);
		$msgs = $this->messages($row);
		if (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
			$this->refreshCountdown($channel, $cfg, $row, $now);
			$this->unpin($channel, (int)$msgs['countdown']['id']);
		}
		$this->deleteMessages($channel, $row, ['day', 'soon']);
	}

	// ---- Texte ---------------------------------------------------------------------

	/**
	 * Text einer Nachricht zu einem Zeitpunkt.
	 */
	public function render(Channel $channel, array $cfg, array $row, string $key, int $now): string {
		$status = (string)$row['status'];
		$template = $this->text($cfg, $key);
		if ($key === 'countdown') {
			$template = match ($status) {
				'live' => $this->text($cfg, 'live'),
				'ended' => !empty($cfg['end']) ? $this->text($cfg, 'end') : $this->text($cfg, 'countdown'),
				'cancelled' => "❌ <b>{titel}</b> fällt aus.\nGeplant war {datum}, {uhrzeit} Uhr.",
				'expired' => "📺 <b>{titel}</b>\n{datum}, {uhrzeit} Uhr",
				default => $template,
			};
		}
		return $this->fill($channel, $row, $template, $now);
	}

	private function fill(Channel $channel, array $row, string $template, int $now): string {
		$tz = $this->tz($channel);
		$start = (int)$row['starts_at'];
		$local = (new DateTimeImmutable('@' . $start))->setTimezone($tz);
		$date = ScheduleEngine::WEEKDAYS[(int)$local->format('N')] . ', ' . $local->format('j') . '. ' . ScheduleEngine::MONTHS[(int)$local->format('n')] . ' ' . $local->format('Y');
		$short = ScheduleEngine::WEEKDAYS_SHORT[(int)$local->format('N')] . '., ' . $local->format('d.m.Y, H:i');
		$minutes = max(0, (int)ceil(($start - $now) / 60));
		$duration = $row['status'] === 'ended' && $row['started_at'] !== null && $row['ended_at'] !== null
			? (int)$row['duration'] * 60 : null;
		$values = [
			'titel' => TelegramHtml::escape((string)$row['title']),
			// Telegram zeigt das Datum in Sprache und Zeitzone der Lesenden; der Text dazwischen ist der Ersatz für ältere Apps
			'beginn' => '<tg-time unix="' . $start . '" format="wDt">' . $short . ' Uhr</tg-time>',
			'datum' => $date,
			'uhrzeit' => $local->format('H:i'),
			'countdown' => $this->countdownPhrase($start, $now, (string)$row['status']),
			'minuten' => (string)max(1, $minutes),
			'link' => TelegramHtml::escape((string)($row['link'] ?? '')),
			'dauer' => $duration !== null ? self::durationLabel($duration) : 'gerade eben',
		];
		$text = preg_replace_callback('/\{([a-z]+)\}/', static fn ($m) => $values[$m[1]] ?? $m[0], $template) ?? $template;
		return TelegramHtml::sanitize($text);
	}

	/**
	 * „Noch 2 Tage, 4 Std.“ – in der letzten Stunde zählt Telegram selbst minutengenau („in 12 Minuten“).
	 */
	public function countdownPhrase(int $start, int $now, string $status = 'planned'): string {
		if ($status === 'live') {
			return '<b>Jetzt live!</b>';
		}
		$left = $start - $now;
		if ($left <= 60) {
			return '<b>Beginnt gleich</b>';
		}
		if ($left <= 3600) {
			$min = (int)ceil($left / 60);
			return '<b>Beginnt <tg-time unix="' . $start . '" format="r">in ' . $min . ' Min.</tg-time></b>';
		}
		return '<b>Noch ' . self::remaining($left) . '</b>';
	}

	/** Restzeit in Worten, gerundet je nach Abstand (Tage → Stunden → 5 Minuten). */
	public static function remaining(int $seconds): string {
		$days = intdiv($seconds, 86400);
		$hours = intdiv($seconds % 86400, 3600);
		$minutes = intdiv($seconds % 3600, 60);
		if ($days >= 7) {
			return $days . ' Tage';
		}
		if ($days >= 1) {
			return $days . ($days === 1 ? ' Tag' : ' Tage') . ($hours > 0 ? ', ' . $hours . ' Std.' : '');
		}
		$minutes -= $minutes % 5;
		if ($hours >= 1) {
			return $hours . ' Std.' . ($minutes > 0 ? ' ' . $minutes . ' Min.' : '');
		}
		return max(1, $minutes) . ' Min.';
	}

	public static function durationLabel(int $seconds): string {
		$h = intdiv($seconds, 3600);
		$m = intdiv($seconds % 3600, 60);
		if ($h === 0) {
			return max(1, $m) . ' Min.';
		}
		return $h . ' Std.' . ($m > 0 ? ' ' . $m . ' Min.' : '');
	}

	private function markup(array $row, string $key): ?array {
		$link = (string)($row['link'] ?? '');
		if ($link === '' || !preg_match('#^https?://#i', $link) || in_array($row['status'], ['ended', 'cancelled', 'expired'], true)) {
			return null;
		}
		$label = $row['status'] === 'live' || $key === 'live' ? '▶️ Jetzt zuschauen' : '🔔 Zum Livestream';
		return ['inline_keyboard' => [[['text' => $label, 'url' => $link]]]];
	}

	// ---- Telegram ------------------------------------------------------------------

	private function postCountdown(Channel $channel, array $cfg, array $row, int $now): void {
		$text = $this->render($channel, $cfg, $row, 'countdown', $now);
		$sent = $this->send($channel, $text, $this->markup($row, 'countdown'), false);
		if ($sent === null) {
			return;
		}
		$this->saveMessage($row, 'countdown', ['id' => $sent['id'], 'text' => $sent['text']]);
		$this->logSent($channel, $row, 'Countdown', $sent);
		if (!empty($cfg['pin'])) {
			try {
				$this->telegram->call($this->channels->getToken($channel), 'pinChatMessage', [
					'chat_id' => $channel->getChatId(), 'message_id' => $sent['id'], 'disable_notification' => true,
				]);
			} catch (\Throwable $e) {
				$this->logger->info('Telegram-Planer: Countdown nicht angeheftet: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}

	/** Countdown-Nachricht bearbeiten, wenn sich der Text geändert hat. */
	private function refreshCountdown(Channel $channel, array $cfg, array $row, int $now): bool {
		$msgs = $this->messages($row);
		$msg = $msgs['countdown'] ?? null;
		if ($msg === null) {
			return false;
		}
		$text = $this->render($channel, $cfg, $row, 'countdown', $now);
		if ($text === ($msg['text'] ?? '')) {
			return false;
		}
		$params = [
			'chat_id' => $channel->getChatId(),
			'message_id' => (int)$msg['id'],
			'text' => $text,
			'parse_mode' => 'HTML',
			'link_preview_options' => ['is_disabled' => true],
		];
		$markup = $this->markup($row, 'countdown');
		$params['reply_markup'] = $markup ?? ['inline_keyboard' => []];
		try {
			$this->callWithFallback($channel, 'editMessageText', $params);
		} catch (TelegramException $e) {
			$m = $e->getMessage();
			if (str_contains($m, 'not modified')) {
				// gleich geblieben
			} elseif (str_contains($m, 'not found') || str_contains($m, "can't be edited")) {
				$msg['gone'] = true;
			} else {
				$this->logger->info('Telegram-Planer: Countdown nicht aktualisiert: ' . $m, ['app' => Application::APP_ID]);
				return false;
			}
		}
		$msg['text'] = $text;
		$this->saveMessage($row, 'countdown', $msg);
		return true;
	}

	private function postReminder(Channel $channel, array $cfg, array $row, string $key, int $now): void {
		$text = $this->render($channel, $cfg, $row, $key, $now);
		$sent = $this->send($channel, $text, $this->markup($row, $key), false);
		if ($sent === null) {
			return;
		}
		$this->saveMessage($row, $key, ['id' => $sent['id']]);
		$this->logSent($channel, $row, ['day' => 'Erinnerung am Vortag', 'soon' => 'Erinnerung kurz vorher', 'live' => 'Jetzt live'][$key] ?? $key, $sent);
	}

	/** @return array{id:int,text:string}|null */
	private function send(Channel $channel, string $text, ?array $markup, bool $silent): ?array {
		$params = [
			'chat_id' => $channel->getChatId(),
			'text' => $text,
			'parse_mode' => 'HTML',
			'link_preview_options' => ['is_disabled' => true],
			'disable_notification' => $silent,
		];
		if ($markup !== null) {
			$params['reply_markup'] = $markup;
		}
		try {
			[$result, $used] = $this->callWithFallback($channel, 'sendMessage', $params);
			return isset($result['message_id']) ? ['id' => (int)$result['message_id'], 'text' => $used] : null;
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Livestream-Nachricht in „' . $channel->getName() . '“ nicht gesendet: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			$this->logFailure($channel, $text, $e->getMessage());
			return null;
		}
	}

	/**
	 * Aufruf; kennt Telegram die Datums-Markierung nicht, noch einmal ohne sie.
	 *
	 * @return array{0:mixed,1:string} Ergebnis und tatsächlich gesendeter Text
	 */
	private function callWithFallback(Channel $channel, string $method, array $params): array {
		$token = $this->channels->getToken($channel);
		try {
			return [$this->telegram->call($token, $method, $params), (string)$params['text']];
		} catch (TelegramException $e) {
			if (!str_contains($params['text'], '<tg-time') || !str_contains(strtolower($e->getMessage()), 'entit')) {
				throw $e;
			}
			$params['text'] = preg_replace('#</?tg-time[^>]*>#', '', $params['text']) ?? $params['text'];
			return [$this->telegram->call($token, $method, $params), (string)$params['text']];
		}
	}

	private function unpin(Channel $channel, int $messageId): void {
		try {
			$this->telegram->call($this->channels->getToken($channel), 'unpinChatMessage', ['chat_id' => $channel->getChatId(), 'message_id' => $messageId]);
		} catch (\Throwable) {
		}
	}

	private function deleteMessages(Channel $channel, array $row, array $keys): void {
		$row = $this->row((int)$row['id']);
		$msgs = $this->messages($row);
		$changed = false;
		foreach ($keys as $key) {
			if (!isset($msgs[$key]['id']) || !empty($msgs[$key]['deleted'])) {
				continue;
			}
			try {
				$this->telegram->call($this->channels->getToken($channel), 'deleteMessage', ['chat_id' => $channel->getChatId(), 'message_id' => (int)$msgs[$key]['id']]);
			} catch (\Throwable) {
			}
			$msgs[$key]['deleted'] = true;
			$changed = true;
		}
		if ($changed) {
			$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['messages' => json_encode($msgs)]);
		}
	}

	private function logSent(Channel $channel, array $row, string $what, array $sent): void {
		$entry = new LogEntry();
		$entry->setUserId($channel->getUserId());
		$entry->setChannelId((int)$channel->getId());
		$entry->setChannelName($channel->getName());
		$entry->setPostTitle(mb_substr('Livestream: ' . $row['title'] . ' – ' . $what, 0, 255));
		$entry->setOccurrence(time());
		$entry->setSentAt(time());
		$entry->setStatus(LogEntry::STATUS_OK);
		$entry->setMessageId($sent['id']);
		$entry->setMessageIds(json_encode([$sent['id']]));
		$entry->setChatId((string)$channel->getChatId());
		$entry->setContent(mb_substr((string)$sent['text'], 0, 4000));
		$entry->setManual(false);
		$this->log->insert($entry);
	}

	private function logFailure(Channel $channel, string $text, string $error): void {
		$entry = new LogEntry();
		$entry->setUserId($channel->getUserId());
		$entry->setChannelId((int)$channel->getId());
		$entry->setChannelName($channel->getName());
		$entry->setPostTitle('Livestream');
		$entry->setOccurrence(time());
		$entry->setSentAt(time());
		$entry->setStatus(LogEntry::STATUS_ERROR);
		$entry->setError(mb_substr($error, 0, 2000));
		$entry->setContent(mb_substr($text, 0, 4000));
		$entry->setManual(false);
		$this->log->insert($entry);
	}

	// ---- Datensätze ----------------------------------------------------------------

	private function row(int $id): array {
		$row = $this->store->one(self::TABLE, ['id' => $id]);
		if ($row === null) {
			throw new NotFoundException('Livestream nicht gefunden.');
		}
		return $row;
	}

	private function messages(array $row): array {
		$m = json_decode((string)($row['messages'] ?? ''), true);
		return is_array($m) ? $m : [];
	}

	private function saveMessage(array $row, string $key, array $value): void {
		$fresh = $this->row((int)$row['id']);
		$msgs = $this->messages($fresh);
		$msgs[$key] = $value;
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['messages' => json_encode($msgs, JSON_UNESCAPED_UNICODE), 'updated_at' => time()]);
	}

	// ---- Oberfläche ----------------------------------------------------------------

	/** Livestreams der Kanäle, auf die jemand Zugriff hat. */
	public function list(string $userId): array {
		$channels = [];
		foreach ($this->channels->list($userId) as $c) {
			$channels[(int)$c->getId()] = $c;
		}
		$out = [];
		$rows = [];
		foreach (array_chunk(array_keys($channels), 500) as $chunk) {
			foreach ($this->store->select(self::TABLE, ['channel_id' => ['in', $chunk]], ['starts_at' => 'DESC'], 100) as $row) {
				$rows[] = $row;
			}
		}
		usort($rows, static fn ($a, $b) => (int)$b['starts_at'] <=> (int)$a['starts_at']);
		$now = time();
		foreach (array_slice($rows, 0, 100) as $row) {
			$out[] = $this->present($channels[(int)$row['channel_id']], $row, $now);
		}
		$settings = [];
		foreach ($channels as $id => $c) {
			$role = $this->access->roleFor($c, $userId);
			$settings[] = [
				'channelId' => $id,
				'name' => $c->getName(),
				'canEdit' => $role === AccessService::OWNER,
				'canCreate' => AccessService::atLeast($role, AccessService::EDITOR),
				'canModerate' => AccessService::atLeast($role, AccessService::MODERATOR),
				'public' => self::telegramLink($c) !== null,
				'timezone' => $this->tz($c)->getName(),
				'settings' => $this->settings($c),
			];
		}
		return ['streams' => $out, 'channels' => $settings, 'defaults' => self::TEXTS];
	}

	public function present(Channel $channel, array $row, int $now): array {
		$cfg = $this->settings($channel);
		$msgs = $this->messages($row);
		$start = (int)$row['starts_at'];
		$steps = [];
		if (!empty($cfg['countdown']) || isset($msgs['countdown'])) {
			$at = (int)$cfg['countdownDays'] === 0 ? (int)$row['created_at'] : max((int)$row['created_at'], $start - (int)$cfg['countdownDays'] * 86400);
			$steps[] = ['key' => 'countdown', 'label' => 'Countdown-Nachricht', 'at' => $at, 'done' => isset($msgs['countdown'])];
		}
		if (!empty($cfg['day']) || isset($msgs['day'])) {
			$steps[] = ['key' => 'day', 'label' => 'Erinnerung am Vortag', 'at' => $this->dayBefore($channel, $cfg, $start), 'done' => isset($msgs['day'])];
		}
		if (!empty($cfg['soon']) || isset($msgs['soon'])) {
			$steps[] = ['key' => 'soon', 'label' => 'Erinnerung ' . (int)$cfg['soonMinutes'] . ' Min. vorher', 'at' => $start - (int)$cfg['soonMinutes'] * 60, 'done' => isset($msgs['soon'])];
		}
		if (!empty($cfg['live']) || isset($msgs['live'])) {
			$steps[] = ['key' => 'live', 'label' => '„Jetzt live“', 'at' => $row['started_at'] !== null ? (int)$row['started_at'] : $start, 'done' => isset($msgs['live'])];
		}
		$plannedEnd = ($row['started_at'] !== null ? (int)$row['started_at'] : $start) + (int)$row['duration'] * 60;
		$steps[] = ['key' => 'end', 'label' => !empty($cfg['end']) ? 'Countdown wird zum Rückblick' : 'Ende', 'at' => $row['ended_at'] !== null ? (int)$row['ended_at'] : $plannedEnd,
			'done' => in_array($row['status'], ['ended', 'cancelled', 'expired'], true)];
		foreach ($steps as &$s) {
			// Zeitpunkte, die schon vorbei waren, als der Livestream erkannt wurde, werden übersprungen
			$over = in_array($row['status'], ['ended', 'cancelled', 'expired'], true) && $s['key'] !== 'end'
				|| $row['status'] === 'live' && in_array($s['key'], ['countdown', 'day', 'soon'], true);
			$s['skipped'] = !$s['done'] && ($s['at'] < (int)$row['created_at'] - 60 || $over);
			// nach dem Start aufgeräumt
			$s['removed'] = !empty($msgs[$s['key']]['deleted']);
		}
		unset($s);
		return [
			'id' => (int)$row['id'],
			'channelId' => (int)$row['channel_id'],
			'channelName' => $channel->getName(),
			'timezone' => $this->tz($channel)->getName(),
			'source' => (string)$row['source'],
			'title' => (string)$row['title'],
			'startsAt' => $start,
			'duration' => (int)$row['duration'],
			'link' => (string)($row['link'] ?? ''),
			'status' => (string)$row['status'],
			'startedAt' => $row['started_at'] !== null ? (int)$row['started_at'] : null,
			'endedAt' => $row['ended_at'] !== null ? (int)$row['ended_at'] : null,
			'countdownLink' => isset($msgs['countdown']['id']) ? TextTools::messageLink($channel->getChatId(), (int)$msgs['countdown']['id']) : null,
			'steps' => $steps,
			'preview' => $this->render($channel, $cfg, $row, 'countdown', $now),
		];
	}

	/**
	 * Von Hand anlegen (z. B. für YouTube) oder ändern.
	 *
	 * @throws ValidationException
	 */
	public function save(string $userId, ?int $id, array $data): array {
		$now = time();
		if ($id !== null) {
			$row = $this->row($id);
			$channel = $this->channels->get((int)$row['channel_id'], $userId);
		} else {
			$channel = $this->channels->get((int)($data['channelId'] ?? 0), $userId);
			$row = null;
		}
		if (!AccessService::atLeast($this->access->roleFor($channel, $userId), AccessService::EDITOR)) {
			throw new ValidationException('Du darfst in diesem Kanal keine Livestreams anlegen.');
		}
		$values = [];
		if (array_key_exists('title', $data)) {
			$title = trim((string)$data['title']);
			if ($title === '') {
				throw new ValidationException('Bitte einen Titel angeben.');
			}
			$values['title'] = mb_substr($title, 0, 255);
		}
		if (array_key_exists('link', $data)) {
			$link = trim((string)$data['link']);
			if ($link !== '' && !preg_match('#^https?://\S+$#i', $link)) {
				throw new ValidationException('Der Link muss mit https:// beginnen.');
			}
			$values['link'] = $link !== '' ? mb_substr($link, 0, 1000) : null;
		}
		if (array_key_exists('duration', $data)) {
			$values['duration'] = max(5, min(720, (int)$data['duration']));
		}
		if (isset($data['date']) || isset($data['time'])) {
			if ($row !== null && $row['source'] === 'telegram') {
				throw new ValidationException('Die Zeit eines in Telegram geplanten Livestreams lässt sich nur in Telegram ändern.');
			}
			$tz = $this->tz($channel);
			$days = CivilDate::parse((string)($data['date'] ?? ''));
			if ($days === null || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', (string)($data['time'] ?? ''), $m)) {
				throw new ValidationException('Bitte Datum und Uhrzeit angeben.');
			}
			$starts = CivilDate::localTimestamp($days, (int)$m[1], (int)$m[2], $tz);
			if ($starts < $now - 300 && ($row === null || $row['status'] === 'planned')) {
				throw new ValidationException('Der Beginn liegt in der Vergangenheit.');
			}
			$values['starts_at'] = $starts;
		}
		if ($row === null) {
			if (!isset($values['starts_at'])) {
				throw new ValidationException('Bitte Datum und Uhrzeit angeben.');
			}
			$id = $this->store->insert(self::TABLE, $values + [
				'channel_id' => (int)$channel->getId(),
				'source' => 'manual',
				'title' => 'Livestream',
				'duration' => 90,
				'status' => 'planned',
				'created_by' => $userId,
				'created_at' => $now,
				'updated_at' => $now,
			]);
		} else {
			if (in_array($row['status'], ['ended', 'cancelled', 'expired'], true) && isset($values['starts_at'])) {
				throw new ValidationException('Ein beendeter Livestream lässt sich nicht neu planen.');
			}
			$this->store->update(self::TABLE, ['id' => $id], $values + ['updated_at' => $now]);
		}
		$fresh = $this->row($id);
		// Countdown sofort posten bzw. anpassen
		$this->tickStream($channel, $this->settings($channel), $fresh, $now);
		return $this->present($channel, $this->row($id), $now);
	}

	/**
	 * Knöpfe in der Oberfläche.
	 *
	 * @throws ValidationException
	 */
	public function action(string $userId, int $id, string $action): array {
		$row = $this->row($id);
		$channel = $this->channels->get((int)$row['channel_id'], $userId);
		if (!AccessService::atLeast($this->access->roleFor($channel, $userId), AccessService::EDITOR)) {
			throw new ValidationException('Dafür fehlt dir das Recht in diesem Kanal.');
		}
		$cfg = $this->settings($channel);
		$now = time();
		switch ($action) {
			case 'countdown':
				if ($row['status'] !== 'planned') {
					throw new ValidationException('Der Livestream läuft schon oder ist vorbei.');
				}
				if (isset($this->messages($row)['countdown'])) {
					throw new ValidationException('Die Countdown-Nachricht ist schon im Kanal.');
				}
				$this->postCountdown($channel, $cfg, $row, $now);
				break;
			case 'live':
				if ($row['status'] !== 'planned') {
					throw new ValidationException('Der Livestream ist nicht mehr geplant.');
				}
				$this->goLive($channel, $cfg, $row, $now);
				break;
			case 'end':
				if ($row['status'] !== 'live') {
					throw new ValidationException('Der Livestream läuft nicht.');
				}
				$this->finish($channel, $cfg, $row, $now, $now - (int)$row['started_at']);
				break;
			case 'cancel':
				if ($row['status'] !== 'planned') {
					throw new ValidationException('Nur geplante Livestreams lassen sich absagen.');
				}
				$this->cancel($channel, $row, $now);
				break;
			default:
				throw new ValidationException('Unbekannte Aktion.');
		}
		return $this->present($channel, $this->row($id), $now);
	}

	public function delete(string $userId, int $id): void {
		$row = $this->row($id);
		$channel = $this->channels->get((int)$row['channel_id'], $userId);
		if (!AccessService::atLeast($this->access->roleFor($channel, $userId), AccessService::MODERATOR)) {
			throw new ValidationException('Entfernen dürfen nur Eigentümer und Personen mit dem Recht „Freigeben“.');
		}
		$this->store->delete(self::TABLE, ['id' => $id]);
	}

	/**
	 * Vorschau der Texte mit Beispielzeiten (für die Einstellungen).
	 */
	public function preview(Channel $channel, array $cfg): array {
		$now = time();
		$base = ['id' => 0, 'title' => $cfg['title'] ?: 'Livestream', 'link' => self::telegramLink($channel) ?? 'https://example.org/live',
			'duration' => 72, 'started_at' => null, 'ended_at' => null, 'messages' => null, 'created_at' => $now];
		// glatte Uhrzeit, damit das Beispiel wie ein echter Termin aussieht
		$start = (int)(ceil(($now + 2 * 86400 + 4 * 3600 + 10 * 60) / 1800) * 1800);
		$soonStart = $now + 12 * 60;
		return [
			['key' => 'countdown', 'label' => 'Countdown (2 Tage vorher)', 'html' => $this->render($channel, $cfg, $base + ['starts_at' => $start, 'status' => 'planned'], 'countdown', $now)],
			['key' => 'countdown', 'label' => 'Countdown (letzte Stunde)', 'html' => $this->render($channel, $cfg, $base + ['starts_at' => $soonStart, 'status' => 'planned'], 'countdown', $now)],
			['key' => 'day', 'label' => 'Erinnerung am Vortag', 'html' => $this->render($channel, $cfg, $base + ['starts_at' => $start, 'status' => 'planned'], 'day', $now)],
			['key' => 'soon', 'label' => 'Erinnerung kurz vorher', 'html' => $this->render($channel, $cfg, $base + ['starts_at' => $now + (int)$cfg['soonMinutes'] * 60, 'status' => 'planned'], 'soon', $now)],
			['key' => 'live', 'label' => '„Jetzt live“', 'html' => $this->render($channel, $cfg, $base + ['starts_at' => $now, 'status' => 'live', 'started_at' => $now], 'live', $now)],
			['key' => 'end', 'label' => 'Nach dem Ende', 'html' => $this->render($channel, $cfg, $base + ['starts_at' => $now - 4320, 'status' => 'ended', 'started_at' => $now - 4320, 'ended_at' => $now], 'countdown', $now)],
		];
	}
}
