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
 * Countdown-Termine: Livestreams und Veranstaltungen.
 *
 * Zu jedem Termin postet der Planer eine Countdown-Nachricht, die bis zum Beginn mitzählt, erinnert am Vortag und
 * kurz vorher, meldet den Start und zeigt danach einen Rückblick. Auf Wunsch geschieht das zusätzlich in weiteren
 * Kanälen, dort mit Knopf zum Kanal bzw. zum Livestream.
 *
 * Livestreams kommen aus Telegram (der Bot sieht „Livestream geplant / gestartet / beendet“, wenn er Administrator
 * ist) oder werden von Hand angelegt (z. B. für YouTube). Veranstaltungen kommen aus dem Veranstaltungs-Assistenten,
 * auch wiederkehrend: Für jeden Termin entsteht ein eigener Datensatz.
 *
 * Status: planned → live → ended; außerdem cancelled (abgesagt) und expired (nie gestartet).
 */
class LivestreamService {
	public const TABLE = 'tgp_streams';
	public const EVENTS = 'tgp_events';
	public const KEYS = ['countdown', 'day', 'soon', 'live', 'end'];
	public const KINDS = ['livestream', 'event'];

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
		'targets' => [],
		'channelLink' => '',
		'linkLabel' => '',
	];

	public const EVENT_DEFAULTS = [
		'enabled' => true,
		'title' => '',
		'countdown' => true,
		'countdownDays' => 7,
		'pin' => true,
		'day' => false,
		'dayTime' => '18:00',
		'soon' => false,
		'soonMinutes' => 15,
		'live' => true,
		'spontaneous' => false,
		'end' => true,
		'cleanup' => true,
		'texts' => [],
		'targets' => [],
		'channelLink' => '',
		'linkLabel' => '',
	];

	public const TEXTS = [
		'countdown' => "🔴 <b>{titel}</b>\n📅 {beginn}\n📺 Live {wo}\n⏳ {countdown}",
		'day' => "📅 <b>Morgen um {uhrzeit} Uhr:</b> {titel}\nLive {wo}.",
		'soon' => "⏰ <b>In {minuten} Minuten geht’s los:</b> {titel}",
		'live' => "🔴 <b>Jetzt live: {titel}</b>\nSchalte ein – wir sind gerade {wo} auf Sendung.",
		'end' => "✅ <b>{titel}</b> ist beendet ({dauer}).\nDanke fürs Dabeisein!",
	];

	public const EVENT_TEXTS = [
		'countdown' => "📅 <b>{titel}</b>\n🗓 {beginn}\n📍 {ort}\n⏳ {countdown}",
		'day' => "⏰ <b>Morgen um {uhrzeit} Uhr:</b> {titel}\n📍 {ort}",
		'soon' => "🔔 <b>In {minuten} Minuten geht’s los:</b> {titel}\n📍 {ort}",
		'live' => "▶️ <b>Jetzt geht’s los: {titel}</b>\n📍 {ort}",
		'end' => "✅ <b>{titel}</b> ist vorbei. Danke an alle, die dabei waren!\n🔁 Nächstes Mal: {naechstes}",
	];

	/** Zeilen mit diesen Platzhaltern fallen weg, wenn der Platzhalter leer ist (z. B. kein Ort). */
	private const OPTIONAL = ['ort', 'link', 'naechstes'];

	/** Ohne Startsignal aus Telegram gilt ein Livestream so lange nach dem Termin als ausgefallen */
	private const EXPIRE_AFTER = 4 * 3600;

	/** @var array<int, array|null> */
	private array $eventCache = [];

	public function __construct(
		private Store $store,
		private ChannelMapper $channelMapper,
		private ChannelService $channels,
		private StatsService $stats,
		private TelegramClient $telegram,
		private LogEntryMapper $log,
		private SettingsService $settings,
		private AccessService $access,
		private ScheduleEngine $engine,
		private LocationResolver $locations,
		private LoggerInterface $logger,
	) {
	}

	// ---- Einstellungen -------------------------------------------------------------

	/** Livestream-Einstellungen eines Kanals. */
	public function settings(?Channel $channel): array {
		$raw = $channel?->option('livestream');
		return self::withDefaults(is_array($raw) ? $raw : [], 'livestream');
	}

	public static function withDefaults(array $raw, string $kind): array {
		$s = $raw + ($kind === 'event' ? self::EVENT_DEFAULTS : self::DEFAULTS);
		$s['texts'] = is_array($s['texts']) ? $s['texts'] : [];
		$s['targets'] = array_values(array_unique(array_map('intval', is_array($s['targets']) ? $s['targets'] : [])));
		return $s;
	}

	public static function defaultTexts(string $kind): array {
		return $kind === 'event' ? self::EVENT_TEXTS : self::TEXTS;
	}

	/**
	 * Einstellungen aus der Oberfläche prüfen.
	 *
	 * @throws ValidationException
	 */
	public static function normalize(mixed $in, string $kind = 'livestream'): ?array {
		if (!is_array($in)) {
			return null;
		}
		$defaults = $kind === 'event' ? self::EVENT_DEFAULTS : self::DEFAULTS;
		$time = (string)($in['dayTime'] ?? $defaults['dayTime']);
		if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time)) {
			throw new ValidationException('Bitte eine gültige Uhrzeit für die Erinnerung am Vortag angeben.');
		}
		$texts = [];
		$standard = self::defaultTexts($kind);
		foreach (self::KEYS as $key) {
			$t = trim((string)($in['texts'][$key] ?? ''));
			if ($t !== '' && $t !== $standard[$key]) {
				$texts[$key] = mb_substr(TelegramHtml::sanitize($t), 0, 1500);
			}
		}
		$title = trim((string)($in['title'] ?? $defaults['title']));
		$channelLink = trim((string)($in['channelLink'] ?? ''));
		if ($channelLink !== '' && !preg_match('#^https://\S+$#i', $channelLink)) {
			throw new ValidationException('Der Link zum Kanal muss mit https:// beginnen, z. B. https://t.me/+Einladung.');
		}
		$targets = [];
		foreach ((array)($in['targets'] ?? []) as $id) {
			if ((int)$id > 0) {
				$targets[] = (int)$id;
			}
		}
		return [
			'enabled' => !empty($in['enabled']),
			'title' => mb_substr($title !== '' ? $title : (string)$defaults['title'], 0, 120),
			'countdown' => !empty($in['countdown']),
			'countdownDays' => max(0, min(30, (int)($in['countdownDays'] ?? $defaults['countdownDays']))),
			'pin' => !empty($in['pin']),
			'day' => !empty($in['day']),
			'dayTime' => $time,
			'soon' => !empty($in['soon']),
			'soonMinutes' => max(1, min(180, (int)($in['soonMinutes'] ?? $defaults['soonMinutes']))),
			'live' => !empty($in['live']),
			'spontaneous' => !empty($in['spontaneous']),
			'end' => !empty($in['end']),
			'cleanup' => !empty($in['cleanup']),
			'texts' => $texts,
			'targets' => array_values(array_unique(array_slice($targets, 0, 20))),
			'channelLink' => mb_substr($channelLink, 0, 300),
			'linkLabel' => mb_substr(trim((string)($in['linkLabel'] ?? '')), 0, 40),
		];
	}

	/** Einstellungen, die für einen Termin gelten: eigene (Veranstaltung) oder die des Kanals. */
	private function cfgFor(Channel $channel, array $row): array {
		$own = json_decode((string)($row['settings'] ?? ''), true);
		return is_array($own) ? self::withDefaults($own, $this->kind($row)) : $this->settings($channel);
	}

	private function kind(array $row): string {
		return ($row['kind'] ?? 'livestream') === 'event' ? 'event' : 'livestream';
	}

	private function text(array $cfg, string $key, string $kind): string {
		$t = (string)($cfg['texts'][$key] ?? '');
		return $t !== '' ? $t : self::defaultTexts($kind)[$key];
	}

	private function tz(Channel $channel): DateTimeZone {
		return new DateTimeZone($this->settings->getUserTimezone($channel->getUserId()));
	}

	/** Link zum Livestream eines öffentlichen Kanals (öffnet ihn in Telegram). */
	public static function telegramLink(Channel $channel): ?string {
		$id = (string)$channel->getChatId();
		return str_starts_with($id, '@') ? 'https://t.me/' . substr($id, 1) . '?livestream' : null;
	}

	/** Link zum Kanal: eingetragener Einladungslink oder t.me/name bei öffentlichen Kanälen. */
	public static function channelLink(Channel $channel, array $cfg): ?string {
		if (($cfg['channelLink'] ?? '') !== '') {
			return (string)$cfg['channelLink'];
		}
		$id = (string)$channel->getChatId();
		return str_starts_with($id, '@') ? 'https://t.me/' . substr($id, 1) : null;
	}

	/**
	 * Weitere Kanäle, in die jemand posten darf (mindestens „Bearbeiten“), ohne den Hauptkanal.
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	public function allowedTargets(string $userId, int $mainId, array $ids): array {
		$roles = $this->access->rolesFor($userId);
		$out = [];
		foreach ($ids as $id) {
			$id = (int)$id;
			if ($id !== $mainId && AccessService::atLeast($roles[$id] ?? null, AccessService::EDITOR)) {
				$out[] = $id;
			}
		}
		return array_values(array_unique($out));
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

	private function insertTelegramStream(Channel $channel, array $cfg, int $startsAt, int $now): array {
		$id = $this->store->insert(self::TABLE, [
			'channel_id' => (int)$channel->getId(),
			'kind' => 'livestream',
			'source' => 'telegram',
			'title' => (string)$cfg['title'],
			'starts_at' => $startsAt,
			'duration' => 90,
			'link' => self::telegramLink($channel),
			'status' => 'planned',
			'targets' => $this->encodeTargets($this->allowedTargets($channel->getUserId(), (int)$channel->getId(), $cfg['targets']), []),
			'created_at' => $now,
			'updated_at' => $now,
		]);
		return $this->row($id);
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
		$this->tickStream($channel, $cfg, $this->insertTelegramStream($channel, $cfg, $startsAt, $now), $now);
	}

	private function started(Channel $channel, array $cfg, int $now): void {
		$row = $this->openStream((int)$channel->getId(), 'telegram');
		if ($row === null) {
			if (empty($cfg['spontaneous'])) {
				return;
			}
			// spontan gestartet, ohne vorherige Planung
			$row = $this->insertTelegramStream($channel, $cfg, $now, $now);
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
	 * Jede Minute: Countdown posten und weiterzählen, Erinnerungen, Start und Ende.
	 */
	public function tick(int $now): int {
		$done = 0;
		foreach ($this->store->select(self::TABLE, ['status' => ['in', ['planned', 'live']]], ['starts_at' => 'ASC'], 300) as $row) {
			try {
				$channel = $this->channels->getById((int)$row['channel_id']);
			} catch (\Throwable) {
				continue;
			}
			try {
				$done += $this->tickStream($channel, $this->cfgFor($channel, $row), $row, $now);
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Countdown „' . $row['title'] . '“: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
		return $done;
	}

	/** Beginnt und endet zur eingetragenen Zeit (nicht durch ein Signal aus Telegram). */
	private static function timed(array $row): bool {
		return $row['source'] !== 'telegram';
	}

	private function tickStream(Channel $channel, array $cfg, array $row, int $now): int {
		$id = (int)$row['id'];
		$start = (int)$row['starts_at'];
		$actions = 0;

		if ($row['status'] === 'planned') {
			if (self::timed($row) && $now >= $start) {
				$this->goLive($channel, $cfg, $row, $now);
				return 1;
			}
			if ($row['source'] === 'telegram' && $now > $start + self::EXPIRE_AFTER) {
				$this->expire($channel, $cfg, $row, $now);
				return 1;
			}
			foreach ($this->places($channel, $row) as $place) {
				$row = $this->row($id);
				$msgs = $this->msgs($row, $place['target']);
				if (!empty($cfg['countdown']) && !isset($msgs['countdown']) && $this->countdownDue($cfg, $start, $now)) {
					$this->postCountdown($channel, $place, $cfg, $row, $now);
					$actions++;
				} elseif (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
					$actions += $this->refreshCountdown($channel, $place, $cfg, $row, $now) ? 1 : 0;
				}
				$msgs = $this->msgs($this->row($id), $place['target']);
				// Erinnerung am Vortag
				if (!empty($cfg['day']) && !isset($msgs['day'])) {
					$at = $this->dayBefore($channel, $cfg, $start);
					if ($now >= $at && $now < $at + 3 * 3600 && $now < $start) {
						$this->postReminder($channel, $place, $cfg, $this->row($id), 'day', $now);
						$actions++;
					}
				}
				// Erinnerung kurz vorher
				if (!empty($cfg['soon']) && !isset($msgs['soon'])) {
					$at = $start - (int)$cfg['soonMinutes'] * 60;
					if ($now >= $at && $now < $start - 60) {
						$this->postReminder($channel, $place, $cfg, $this->row($id), 'soon', $now);
						$actions++;
					}
				}
			}
			return $actions;
		}

		// läuft
		if (self::timed($row) && $now >= (int)$row['started_at'] + (int)$row['duration'] * 60) {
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

	/** 0 Tage = sofort, sobald der Termin bekannt ist */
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
		$id = (int)$row['id'];
		$this->store->update(self::TABLE, ['id' => $id], ['status' => 'live', 'started_at' => $now, 'updated_at' => $now]);
		foreach ($this->places($channel, $this->row($id)) as $place) {
			$row = $this->row($id);
			$msgs = $this->msgs($row, $place['target']);
			if (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
				$this->refreshCountdown($channel, $place, $cfg, $row, $now);
			}
			if (!empty($cfg['live']) && !isset($msgs['live'])) {
				$this->postReminder($channel, $place, $cfg, $this->row($id), 'live', $now);
			}
			// Erinnerungen sind jetzt überholt
			if (!empty($cfg['cleanup'])) {
				$this->deleteMessages($place, $this->row($id), ['day', 'soon']);
			}
		}
	}

	public function finish(Channel $channel, array $cfg, array $row, int $now, ?int $duration): void {
		$id = (int)$row['id'];
		$this->store->update(self::TABLE, ['id' => $id], [
			'status' => 'ended',
			'ended_at' => $now,
			'duration' => $duration !== null ? max(1, (int)round($duration / 60)) : (int)$row['duration'],
			'started_at' => $row['started_at'] ?? $now,
			'updated_at' => $now,
		]);
		foreach ($this->places($channel, $this->row($id)) as $place) {
			$row = $this->row($id);
			$msgs = $this->msgs($row, $place['target']);
			if (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
				if (!empty($cfg['end'])) {
					$this->refreshCountdown($channel, $place, $cfg, $row, $now);
				}
				$this->unpin($place['channel'], (int)$msgs['countdown']['id']);
			}
			if (!empty($cfg['cleanup'])) {
				$this->deleteMessages($place, $this->row($id), ['day', 'soon', 'live']);
			}
		}
	}

	public function cancel(Channel $channel, array $row, int $now): void {
		$id = (int)$row['id'];
		$this->store->update(self::TABLE, ['id' => $id], ['status' => 'cancelled', 'ended_at' => $now, 'updated_at' => $now]);
		$cfg = $this->cfgFor($channel, $row);
		foreach ($this->places($channel, $this->row($id)) as $place) {
			$row = $this->row($id);
			$msgs = $this->msgs($row, $place['target']);
			if (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
				$this->refreshCountdown($channel, $place, $cfg, $row, $now);
				$this->unpin($place['channel'], (int)$msgs['countdown']['id']);
			}
			$this->deleteMessages($place, $this->row($id), ['day', 'soon', 'live']);
		}
	}

	private function expire(Channel $channel, array $cfg, array $row, int $now): void {
		$id = (int)$row['id'];
		$this->store->update(self::TABLE, ['id' => $id], ['status' => 'expired', 'updated_at' => $now]);
		foreach ($this->places($channel, $this->row($id)) as $place) {
			$row = $this->row($id);
			$msgs = $this->msgs($row, $place['target']);
			if (isset($msgs['countdown']) && empty($msgs['countdown']['gone'])) {
				$this->refreshCountdown($channel, $place, $cfg, $row, $now);
				$this->unpin($place['channel'], (int)$msgs['countdown']['id']);
			}
			$this->deleteMessages($place, $this->row($id), ['day', 'soon']);
		}
	}

	/**
	 * Alle Nachrichten eines Termins aus Telegram löschen und den Termin entfernen
	 * (Countdown einer Veranstaltung ausgeschaltet oder Veranstaltung samt Erinnerungen gelöscht).
	 */
	private function purge(Channel $channel, array $row): void {
		foreach ($this->places($channel, $row) as $place) {
			$this->deleteMessages($place, $this->row((int)$row['id']), self::KEYS);
		}
		$this->store->delete(self::TABLE, ['id' => (int)$row['id']]);
	}

	// ---- Texte ---------------------------------------------------------------------

	/**
	 * Text einer Nachricht zu einem Zeitpunkt, für den Hauptkanal oder einen weiteren Kanal.
	 *
	 * @param array{channel:Channel,target:?int} $place
	 */
	public function render(Channel $channel, array $place, array $cfg, array $row, string $key, int $now): string {
		$status = (string)$row['status'];
		$kind = $this->kind($row);
		$template = $this->text($cfg, $key, $kind);
		if ($key === 'countdown') {
			$template = match ($status) {
				'live' => $this->text($cfg, 'live', $kind),
				'ended' => !empty($cfg['end']) ? $this->text($cfg, 'end', $kind) : $this->text($cfg, 'countdown', $kind),
				'cancelled' => "❌ <b>{titel}</b> fällt aus.\nGeplant war {datum}, {uhrzeit} Uhr.",
				'expired' => "📺 <b>{titel}</b>\n{datum}, {uhrzeit} Uhr",
				default => $template,
			};
		}
		return $this->fill($channel, $place, $cfg, $row, $template, $now);
	}

	private function fill(Channel $channel, array $place, array $cfg, array $row, string $template, int $now): string {
		$tz = $this->tz($channel);
		$kind = $this->kind($row);
		$start = (int)$row['starts_at'];
		$local = (new DateTimeImmutable('@' . $start))->setTimezone($tz);
		$date = ScheduleEngine::WEEKDAYS[(int)$local->format('N')] . ', ' . $local->format('j') . '. ' . ScheduleEngine::MONTHS[(int)$local->format('n')] . ' ' . $local->format('Y');
		$short = ScheduleEngine::WEEKDAYS_SHORT[(int)$local->format('N')] . '., ' . $local->format('d.m.Y, H:i');
		$minutes = max(0, (int)ceil(($start - $now) / 60));
		$duration = $row['status'] === 'ended' && $row['started_at'] !== null && $row['ended_at'] !== null
			? (int)$row['duration'] * 60 : null;
		$link = self::channelLink($channel, $cfg);
		$name = TelegramHtml::escape($channel->getName());
		$kanal = $link !== null ? '<a href="' . TelegramHtml::escape($link) . '">' . $name . '</a>' : '„' . $name . '“';
		$values = [
			'titel' => TelegramHtml::escape((string)$row['title']),
			// Telegram zeigt das Datum in Sprache und Zeitzone der Lesenden; der Text dazwischen ist der Ersatz für ältere Apps
			'beginn' => '<tg-time unix="' . $start . '" format="wDt">' . $short . ' Uhr</tg-time>',
			'datum' => $date,
			'uhrzeit' => $local->format('H:i'),
			'countdown' => $this->countdownPhrase($start, $now, (string)$row['status'], $kind),
			'minuten' => (string)max(1, $minutes),
			'link' => TelegramHtml::escape((string)($row['link'] ?? '')),
			'dauer' => $duration !== null ? self::durationLabel($duration) : 'gerade eben',
			'ort' => TelegramHtml::escape(trim((string)($row['location'] ?? ''))),
			'kanal' => $kanal,
			'wo' => $place['target'] === null ? 'hier im Kanal' : 'im Kanal ' . $kanal,
			'naechstes' => $this->nextLabel($row, $tz),
		];
		$lines = [];
		foreach (explode("\n", $template) as $line) {
			preg_match_all('/\{([a-z]+)\}/', $line, $found);
			$empty = array_filter($found[1], static fn ($k) => in_array($k, self::OPTIONAL, true) && ($values[$k] ?? '') === '');
			if ($empty !== []) {
				continue;
			}
			$lines[] = preg_replace_callback('/\{([a-z]+)\}/', static fn ($m) => $values[$m[1]] ?? $m[0], $line) ?? $line;
		}
		return TelegramHtml::sanitize(implode("\n", $lines));
	}

	/** Nächster Termin einer wiederkehrenden Veranstaltung („Mi., 14.01., 19:30 Uhr“), sonst leer. */
	private function nextLabel(array $row, DateTimeZone $tz): string {
		$next = $this->nextOccurrence($row);
		if ($next === null) {
			return '';
		}
		$local = (new DateTimeImmutable('@' . $next))->setTimezone($tz);
		return ScheduleEngine::WEEKDAYS_SHORT[(int)$local->format('N')] . '., ' . $local->format('d.m., H:i') . ' Uhr';
	}

	private function nextOccurrence(array $row): ?int {
		if (empty($row['event_id'])) {
			return null;
		}
		$event = $this->event((int)$row['event_id']);
		$rule = json_decode((string)($event['recurrence'] ?? ''), true);
		if (!is_array($rule) || $rule === []) {
			return null;
		}
		try {
			return $this->engine->next($rule, (int)$row['starts_at'], $this->locations->forChannel((int)$event['channel_id'], (string)$event['user_id']));
		} catch (\Throwable) {
			return null;
		}
	}

	private function event(int $id): ?array {
		if (!array_key_exists($id, $this->eventCache)) {
			$this->eventCache[$id] = $this->store->one(self::EVENTS, ['id' => $id]);
		}
		return $this->eventCache[$id];
	}

	/**
	 * „Noch 2 Tage, 4 Std.“ – in der letzten Stunde zählt Telegram selbst minutengenau („in 12 Minuten“).
	 */
	public function countdownPhrase(int $start, int $now, string $status = 'planned', string $kind = 'livestream'): string {
		if ($status === 'live') {
			return $kind === 'event' ? '<b>Läuft gerade</b>' : '<b>Jetzt live!</b>';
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

	/**
	 * Knöpfe unter einer Nachricht. Im Hauptkanal der Link (Livestream, Anmeldung …), in weiteren Kanälen
	 * zusätzlich bzw. stattdessen der Knopf zum Kanal.
	 */
	private function markup(Channel $channel, array $place, array $cfg, array $row, string $key): ?array {
		if (in_array($row['status'], ['ended', 'cancelled', 'expired'], true)) {
			return null;
		}
		$kind = $this->kind($row);
		$link = (string)($row['link'] ?? '');
		$hasLink = $link !== '' && preg_match('#^https?://#i', $link);
		$label = (string)($cfg['linkLabel'] ?? '');
		$rows = [];
		if ($hasLink) {
			if ($kind === 'livestream') {
				$label = $row['status'] === 'live' || $key === 'live' ? '▶️ Jetzt zuschauen' : ($label !== '' ? $label : '🔔 Zum Livestream');
			} elseif ($label === '') {
				$label = '🔗 Mehr dazu';
			}
			$rows[] = [['text' => $label, 'url' => $link]];
		}
		if ($place['target'] !== null && ($kind === 'event' || !$hasLink)) {
			$channelLink = self::channelLink($channel, $cfg);
			if ($channelLink !== null) {
				$rows[] = [['text' => '📢 Zu „' . mb_substr($channel->getName(), 0, 40) . '“', 'url' => $channelLink]];
			}
		}
		return $rows !== [] ? ['inline_keyboard' => $rows] : null;
	}

	/** Knöpfe für die Vorschau in der Oberfläche: [[{text, url}]] */
	private static function buttons(?array $markup): array {
		return $markup['inline_keyboard'] ?? [];
	}

	// ---- Telegram ------------------------------------------------------------------

	/** @param array{channel:Channel,target:?int} $place */
	private function postCountdown(Channel $channel, array $place, array $cfg, array $row, int $now): void {
		$text = $this->render($channel, $place, $cfg, $row, 'countdown', $now);
		$markup = $this->markup($channel, $place, $cfg, $row, 'countdown');
		$sent = $this->send($place['channel'], $text, $markup, false, $row);
		if ($sent === null) {
			return;
		}
		$this->saveMessage($row, $place['target'], 'countdown', ['id' => $sent['id'], 'text' => $sent['text'], 'buttons' => json_encode($markup)]);
		$this->logSent($place, $row, 'Countdown', $sent);
		if (!empty($cfg['pin'])) {
			try {
				$this->telegram->call($this->channels->getToken($place['channel']), 'pinChatMessage', [
					'chat_id' => $place['channel']->getChatId(), 'message_id' => $sent['id'], 'disable_notification' => true,
				]);
			} catch (\Throwable $e) {
				$this->logger->info('Telegram-Planer: Countdown nicht angeheftet: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
	}

	/** Countdown-Nachricht bearbeiten, wenn sich der Text geändert hat. */
	private function refreshCountdown(Channel $channel, array $place, array $cfg, array $row, int $now): bool {
		$msg = $this->msgs($row, $place['target'])['countdown'] ?? null;
		if ($msg === null) {
			return false;
		}
		$text = $this->render($channel, $place, $cfg, $row, 'countdown', $now);
		$markup = $this->markup($channel, $place, $cfg, $row, 'countdown');
		$buttons = json_encode($markup);
		if ($text === ($msg['text'] ?? '') && $buttons === ($msg['buttons'] ?? $buttons)) {
			return false;
		}
		$params = [
			'chat_id' => $place['channel']->getChatId(),
			'message_id' => (int)$msg['id'],
			'text' => $text,
			'parse_mode' => 'HTML',
			'link_preview_options' => ['is_disabled' => true],
			'reply_markup' => $markup ?? ['inline_keyboard' => []],
		];
		try {
			$this->callWithFallback($place['channel'], 'editMessageText', $params);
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
		$msg['buttons'] = $buttons;
		$this->saveMessage($row, $place['target'], 'countdown', $msg);
		return true;
	}

	private function postReminder(Channel $channel, array $place, array $cfg, array $row, string $key, int $now): void {
		$text = $this->render($channel, $place, $cfg, $row, $key, $now);
		$sent = $this->send($place['channel'], $text, $this->markup($channel, $place, $cfg, $row, $key), false, $row);
		if ($sent === null) {
			return;
		}
		$this->saveMessage($row, $place['target'], $key, ['id' => $sent['id']]);
		$label = ['day' => 'Erinnerung am Vortag', 'soon' => 'Erinnerung kurz vorher', 'live' => $this->kind($row) === 'event' ? 'Start' : 'Jetzt live'][$key] ?? $key;
		$this->logSent($place, $row, $label, $sent);
	}

	/** @return array{id:int,text:string}|null */
	private function send(Channel $target, string $text, ?array $markup, bool $silent, array $row): ?array {
		$params = [
			'chat_id' => $target->getChatId(),
			'text' => $text,
			'parse_mode' => 'HTML',
			'link_preview_options' => ['is_disabled' => true],
			'disable_notification' => $silent,
		];
		if ($markup !== null) {
			$params['reply_markup'] = $markup;
		}
		try {
			[$result, $used] = $this->callWithFallback($target, 'sendMessage', $params);
			return isset($result['message_id']) ? ['id' => (int)$result['message_id'], 'text' => $used] : null;
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Countdown-Nachricht in „' . $target->getName() . '“ nicht gesendet: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			$this->logFailure($target, $row, $text, $e->getMessage());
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

	private function deleteMessages(array $place, array $row, array $keys): void {
		$row = $this->row((int)$row['id']);
		$msgs = $this->msgs($row, $place['target']);
		$changed = false;
		foreach ($keys as $key) {
			if (!isset($msgs[$key]['id']) || !empty($msgs[$key]['deleted'])) {
				continue;
			}
			try {
				$this->telegram->call($this->channels->getToken($place['channel']), 'deleteMessage', ['chat_id' => $place['channel']->getChatId(), 'message_id' => (int)$msgs[$key]['id']]);
			} catch (\Throwable) {
			}
			$msgs[$key]['deleted'] = true;
			$changed = true;
		}
		if ($changed) {
			$this->storeMessages($row, $place['target'], $msgs);
		}
	}

	private function logSent(array $place, array $row, string $what, array $sent): void {
		/** @var Channel $channel */
		$channel = $place['channel'];
		$entry = new LogEntry();
		$entry->setUserId($channel->getUserId());
		$entry->setChannelId((int)$channel->getId());
		$entry->setChannelName($channel->getName());
		$prefix = $this->kind($row) === 'event' ? 'Veranstaltung: ' : 'Livestream: ';
		$entry->setPostTitle(mb_substr($prefix . $row['title'] . ' – ' . $what . ($place['target'] !== null ? ' (Hinweis)' : ''), 0, 255));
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

	private function logFailure(Channel $channel, array $row, string $text, string $error): void {
		$entry = new LogEntry();
		$entry->setUserId($channel->getUserId());
		$entry->setChannelId((int)$channel->getId());
		$entry->setChannelName($channel->getName());
		$entry->setPostTitle(mb_substr(($this->kind($row) === 'event' ? 'Veranstaltung: ' : 'Livestream: ') . $row['title'], 0, 255));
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
			throw new NotFoundException('Termin nicht gefunden.');
		}
		return $row;
	}

	/** @return int[] weitere Kanäle eines Termins */
	private function targetIds(array $row): array {
		return array_map('intval', array_keys($this->targetMap($row)));
	}

	private function targetMap(array $row): array {
		$t = json_decode((string)($row['targets'] ?? ''), true);
		return is_array($t) ? $t : [];
	}

	/**
	 * Hauptkanal und weitere Kanäle.
	 *
	 * @return array<int, array{channel:Channel,target:?int}>
	 */
	private function places(Channel $channel, array $row): array {
		$out = [['channel' => $channel, 'target' => null]];
		foreach ($this->targetIds($row) as $id) {
			try {
				$out[] = ['channel' => $this->channels->getById($id), 'target' => $id];
			} catch (\Throwable) {
				// Kanal gelöscht
			}
		}
		return $out;
	}

	private function msgs(array $row, ?int $target): array {
		if ($target === null) {
			$m = json_decode((string)($row['messages'] ?? ''), true);
			return is_array($m) ? $m : [];
		}
		$m = $this->targetMap($row)[(string)$target] ?? [];
		return is_array($m) ? $m : [];
	}

	private function saveMessage(array $row, ?int $target, string $key, array $value): void {
		$fresh = $this->row((int)$row['id']);
		$msgs = $this->msgs($fresh, $target);
		$msgs[$key] = $value;
		$this->storeMessages($fresh, $target, $msgs);
	}

	private function storeMessages(array $row, ?int $target, array $msgs): void {
		if ($target === null) {
			$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['messages' => json_encode($msgs, JSON_UNESCAPED_UNICODE), 'updated_at' => time()]);
			return;
		}
		$map = $this->targetMap($this->row((int)$row['id']));
		$map[(string)$target] = $msgs;
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['targets' => json_encode($map, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT), 'updated_at' => time()]);
	}

	/** @param int[] $ids */
	private function encodeTargets(array $ids, array $existing): ?string {
		if ($ids === []) {
			return null;
		}
		$map = [];
		foreach ($ids as $id) {
			$map[(string)$id] = $existing[(string)$id] ?? [];
		}
		return json_encode($map, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT);
	}

	/**
	 * Weitere Kanäle eines geplanten Termins ändern: hinzugekommene bekommen beim nächsten Durchlauf ihre
	 * Nachrichten, in entfernten werden die bisherigen gelöscht.
	 *
	 * @param int[] $ids
	 */
	private function setTargets(array $row, array $ids): void {
		$map = $this->targetMap($row);
		foreach (array_keys($map) as $old) {
			if (!in_array((int)$old, $ids, true)) {
				try {
					$this->deleteMessages(['channel' => $this->channels->getById((int)$old), 'target' => (int)$old], $row, self::KEYS);
				} catch (\Throwable) {
				}
				$row = $this->row((int)$row['id']);
			}
		}
		$map = $this->targetMap($row);
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['targets' => $this->encodeTargets($ids, $map), 'updated_at' => time()]);
	}

	// ---- Veranstaltungen -----------------------------------------------------------

	/**
	 * Countdown einer Veranstaltung abgleichen: Termin anlegen, ändern oder entfernen.
	 * Wird nach dem Speichern der Veranstaltung und nach jedem Weiterrücken einer wiederkehrenden aufgerufen.
	 */
	public function syncEvent(int $eventId, ?int $now = null): void {
		$now ??= time();
		unset($this->eventCache[$eventId]);
		$event = $this->event($eventId);
		if ($event === null) {
			return;
		}
		try {
			$channel = $this->channels->getById((int)$event['channel_id']);
		} catch (\Throwable) {
			return;
		}
		$raw = json_decode((string)($event['countdown'] ?? ''), true);
		$cfg = is_array($raw) ? self::withDefaults($raw, 'event') : null;
		$planned = $this->store->select(self::TABLE, ['event_id' => $eventId, 'status' => 'planned'], ['starts_at' => 'ASC'], 20);

		if ($cfg === null || empty($cfg['enabled'])) {
			// Countdown ausgeschaltet: geplante Nachrichten wieder entfernen
			foreach ($planned as $row) {
				$this->purge($channel, $row);
			}
			return;
		}

		$start = (int)$event['starts_at'];
		$targets = $this->allowedTargets((string)$event['user_id'], (int)$channel->getId(), $cfg['targets']);
		$values = [
			'title' => (string)$event['title'],
			'location' => mb_substr((string)($event['location'] ?? ''), 0, 255) ?: null,
			'link' => (string)($event['link'] ?? '') !== '' ? (string)$event['link'] : null,
			'duration' => max(5, (int)($event['duration'] ?? 120)),
			'settings' => json_encode($cfg, JSON_UNESCAPED_UNICODE),
			'updated_at' => $now,
		];
		$row = array_shift($planned);
		foreach ($planned as $dupe) {
			$this->purge($channel, $dupe);
		}
		if ($row !== null) {
			if ($start > $now - 60) {
				$values['starts_at'] = $start;
			}
			$this->store->update(self::TABLE, ['id' => (int)$row['id']], $values);
			$this->setTargets($this->row((int)$row['id']), $targets);
			$row = $this->row((int)$row['id']);
		} else {
			if ($start <= $now || $this->store->one(self::TABLE, ['event_id' => $eventId, 'starts_at' => $start]) !== null) {
				return;
			}
			$id = $this->store->insert(self::TABLE, $values + [
				'channel_id' => (int)$channel->getId(),
				'kind' => 'event',
				'source' => 'event',
				'event_id' => $eventId,
				'starts_at' => $start,
				'status' => 'planned',
				'targets' => $this->encodeTargets($targets, []),
				'created_by' => (string)$event['user_id'],
				'created_at' => $now,
			]);
			$row = $this->row($id);
		}
		$this->tickStream($channel, $this->cfgFor($channel, $row), $row, $now);
	}

	/**
	 * Veranstaltung gelöscht: mit Erinnerungen → geplante Countdowns samt Nachrichten entfernen,
	 * sonst laufen sie bis zum Termin weiter (ohne Verbindung zur Veranstaltung).
	 */
	public function forgetEvent(int $eventId, bool $purge): void {
		foreach ($this->store->select(self::TABLE, ['event_id' => $eventId], ['starts_at' => 'ASC'], 500) as $row) {
			if ($purge && $row['status'] === 'planned') {
				try {
					$this->purge($this->channels->getById((int)$row['channel_id']), $row);
					continue;
				} catch (\Throwable) {
				}
			}
			$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['event_id' => null]);
		}
		unset($this->eventCache[$eventId]);
	}

	/** Countdown-Termine einer Veranstaltung für den Editor (neueste zuerst). */
	public function forEvent(int $eventId): array {
		$out = [];
		$now = time();
		foreach ($this->store->select(self::TABLE, ['event_id' => $eventId], ['starts_at' => 'DESC'], 12) as $row) {
			try {
				$out[] = $this->present($this->channels->getById((int)$row['channel_id']), $row, $now);
			} catch (\Throwable) {
			}
		}
		return $out;
	}

	// ---- Oberfläche ----------------------------------------------------------------

	/** Livestreams der Kanäle, auf die jemand Zugriff hat. */
	public function list(string $userId): array {
		$channels = [];
		foreach ($this->channels->list($userId) as $c) {
			$channels[(int)$c->getId()] = $c;
		}
		$rows = [];
		foreach (array_chunk(array_keys($channels), 500) as $chunk) {
			foreach ($this->store->select(self::TABLE, ['channel_id' => ['in', $chunk], 'kind' => 'livestream'], ['starts_at' => 'DESC'], 100) as $row) {
				$rows[] = $row;
			}
		}
		usort($rows, static fn ($a, $b) => (int)$b['starts_at'] <=> (int)$a['starts_at']);
		$now = time();
		$out = [];
		foreach (array_slice($rows, 0, 100) as $row) {
			$out[] = $this->present($channels[(int)$row['channel_id']], $row, $now);
		}
		return ['streams' => $out, 'channels' => $this->channelEntries($userId, $channels), 'defaults' => self::TEXTS, 'eventDefaults' => self::EVENT_TEXTS];
	}

	/** Kanäle mit Rechten und Livestream-Einstellungen (auch für den Veranstaltungs-Editor). */
	public function channelEntries(string $userId, ?array $channels = null): array {
		if ($channels === null) {
			$channels = [];
			foreach ($this->channels->list($userId) as $c) {
				$channels[(int)$c->getId()] = $c;
			}
		}
		$out = [];
		foreach ($channels as $id => $c) {
			$role = $this->access->roleFor($c, $userId);
			$out[] = [
				'channelId' => $id,
				'name' => $c->getName(),
				'canEdit' => $role === AccessService::OWNER,
				'canCreate' => AccessService::atLeast($role, AccessService::EDITOR),
				'canModerate' => AccessService::atLeast($role, AccessService::MODERATOR),
				'public' => self::telegramLink($c) !== null,
				'channelLink' => self::channelLink($c, []),
				'timezone' => $this->tz($c)->getName(),
				'settings' => $this->settings($c),
			];
		}
		return $out;
	}

	public function present(Channel $channel, array $row, int $now): array {
		$cfg = $this->cfgFor($channel, $row);
		$kind = $this->kind($row);
		$msgs = $this->msgs($row, null);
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
			$steps[] = ['key' => 'live', 'label' => $kind === 'event' ? '„Jetzt geht’s los“' : '„Jetzt live“', 'at' => $row['started_at'] !== null ? (int)$row['started_at'] : $start, 'done' => isset($msgs['live'])];
		}
		$plannedEnd = ($row['started_at'] !== null ? (int)$row['started_at'] : $start) + (int)$row['duration'] * 60;
		$steps[] = ['key' => 'end', 'label' => !empty($cfg['end']) ? 'Countdown wird zum Rückblick' : 'Ende', 'at' => $row['ended_at'] !== null ? (int)$row['ended_at'] : $plannedEnd,
			'done' => in_array($row['status'], ['ended', 'cancelled', 'expired'], true)];
		foreach ($steps as &$s) {
			// Zeitpunkte, die schon vorbei waren, als der Termin erkannt wurde, werden übersprungen
			$over = in_array($row['status'], ['ended', 'cancelled', 'expired'], true) && $s['key'] !== 'end'
				|| $row['status'] === 'live' && in_array($s['key'], ['countdown', 'day', 'soon'], true);
			$s['skipped'] = !$s['done'] && ($s['at'] < (int)$row['created_at'] - 60 || $over);
			// nach dem Start aufgeräumt
			$s['removed'] = !empty($msgs[$s['key']]['deleted']);
		}
		unset($s);
		$main = ['channel' => $channel, 'target' => null];
		$targets = [];
		$targetPreview = null;
		foreach ($this->places($channel, $row) as $place) {
			if ($place['target'] === null) {
				continue;
			}
			$tm = $this->msgs($row, $place['target']);
			$targets[] = [
				'channelId' => $place['target'],
				'name' => $place['channel']->getName(),
				'posted' => isset($tm['countdown']),
				'countdownLink' => isset($tm['countdown']['id']) ? TextTools::messageLink($place['channel']->getChatId(), (int)$tm['countdown']['id']) : null,
			];
			$targetPreview ??= [
				'channelId' => $place['target'],
				'name' => $place['channel']->getName(),
				'html' => $this->render($channel, $place, $cfg, $row, 'countdown', $now),
				'buttons' => self::buttons($this->markup($channel, $place, $cfg, $row, 'countdown')),
			];
		}
		return [
			'id' => (int)$row['id'],
			'kind' => $kind,
			'eventId' => !empty($row['event_id']) ? (int)$row['event_id'] : null,
			'channelId' => (int)$row['channel_id'],
			'channelName' => $channel->getName(),
			'timezone' => $this->tz($channel)->getName(),
			'source' => (string)$row['source'],
			'title' => (string)$row['title'],
			'startsAt' => $start,
			'duration' => (int)$row['duration'],
			'link' => (string)($row['link'] ?? ''),
			'location' => (string)($row['location'] ?? ''),
			'status' => (string)$row['status'],
			'startedAt' => $row['started_at'] !== null ? (int)$row['started_at'] : null,
			'endedAt' => $row['ended_at'] !== null ? (int)$row['ended_at'] : null,
			'countdownLink' => isset($msgs['countdown']['id']) ? TextTools::messageLink($channel->getChatId(), (int)$msgs['countdown']['id']) : null,
			'pinned' => !empty($cfg['pin']),
			'countdownEnabled' => !empty($cfg['countdown']),
			'steps' => $steps,
			'targets' => $targets,
			'preview' => $this->render($channel, $main, $cfg, $row, 'countdown', $now),
			'buttons' => self::buttons($this->markup($channel, $main, $cfg, $row, 'countdown')),
			'targetPreview' => $targetPreview,
		];
	}

	/**
	 * Livestream von Hand anlegen (z. B. für YouTube) oder ändern.
	 *
	 * @throws ValidationException
	 */
	public function save(string $userId, ?int $id, array $data): array {
		$now = time();
		if ($id !== null) {
			$row = $this->row($id);
			$channel = $this->channels->get((int)$row['channel_id'], $userId);
			if ($this->kind($row) === 'event') {
				throw new ValidationException('Diesen Termin änderst du in der Veranstaltung.');
			}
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
		$targets = null;
		if (array_key_exists('targets', $data) && is_array($data['targets'])) {
			$targets = $this->allowedTargets($userId, (int)$channel->getId(), $data['targets']);
		}
		if ($row === null) {
			if (!isset($values['starts_at'])) {
				throw new ValidationException('Bitte Datum und Uhrzeit angeben.');
			}
			$targets ??= $this->allowedTargets($userId, (int)$channel->getId(), $this->settings($channel)['targets']);
			$id = $this->store->insert(self::TABLE, $values + [
				'channel_id' => (int)$channel->getId(),
				'kind' => 'livestream',
				'source' => 'manual',
				'title' => 'Livestream',
				'duration' => 90,
				'status' => 'planned',
				'targets' => $this->encodeTargets($targets, []),
				'created_by' => $userId,
				'created_at' => $now,
				'updated_at' => $now,
			]);
		} else {
			if (in_array($row['status'], ['ended', 'cancelled', 'expired'], true) && isset($values['starts_at'])) {
				throw new ValidationException('Ein beendeter Livestream lässt sich nicht neu planen.');
			}
			$this->store->update(self::TABLE, ['id' => $id], $values + ['updated_at' => $now]);
			if ($targets !== null && in_array($row['status'], ['planned', 'live'], true)) {
				$this->setTargets($this->row($id), $targets);
			}
		}
		$fresh = $this->row($id);
		// Countdown sofort posten bzw. anpassen
		$this->tickStream($channel, $this->cfgFor($channel, $fresh), $fresh, $now);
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
		$cfg = $this->cfgFor($channel, $row);
		$now = time();
		$what = $this->kind($row) === 'event' ? 'Die Veranstaltung' : 'Der Livestream';
		switch ($action) {
			case 'countdown':
				if ($row['status'] !== 'planned') {
					throw new ValidationException($what . ' läuft schon oder ist vorbei.');
				}
				$posted = 0;
				foreach ($this->places($channel, $row) as $place) {
					$row = $this->row($id);
					if (!isset($this->msgs($row, $place['target'])['countdown'])) {
						$this->postCountdown($channel, $place, $cfg, $row, $now);
						$posted++;
					}
				}
				if ($posted === 0) {
					throw new ValidationException('Die Countdown-Nachricht ist schon überall gepostet.');
				}
				break;
			case 'live':
				if ($row['status'] !== 'planned') {
					throw new ValidationException($what . ' ist nicht mehr geplant.');
				}
				$this->goLive($channel, $cfg, $row, $now);
				break;
			case 'end':
				if ($row['status'] !== 'live') {
					throw new ValidationException($what . ' läuft nicht.');
				}
				$this->finish($channel, $cfg, $row, $now, $now - (int)$row['started_at']);
				break;
			case 'cancel':
				if ($row['status'] !== 'planned') {
					throw new ValidationException('Nur geplante Termine lassen sich absagen.');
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
	 *
	 * @param array{title?:string,location?:string,link?:string,recurring?:bool} $sample
	 */
	public function preview(Channel $channel, array $cfg, string $kind = 'livestream', array $sample = []): array {
		$now = time();
		$kind = $kind === 'event' ? 'event' : 'livestream';
		$link = trim((string)($sample['link'] ?? ''));
		$base = [
			'id' => 0,
			'kind' => $kind,
			'source' => $kind === 'event' ? 'event' : 'manual',
			'title' => trim((string)($sample['title'] ?? '')) ?: ($cfg['title'] ?: ($kind === 'event' ? 'Gemeindeabend' : 'Livestream')),
			'link' => $link !== '' ? $link : ($kind === 'livestream' ? (self::telegramLink($channel) ?? 'https://example.org/live') : null),
			'location' => trim((string)($sample['location'] ?? '')),
			'duration' => 72, 'started_at' => null, 'ended_at' => null, 'messages' => null, 'created_at' => $now, 'event_id' => null,
		];
		// glatte Uhrzeit, damit das Beispiel wie ein echter Termin aussieht
		$start = (int)(ceil(($now + 2 * 86400 + 4 * 3600 + 10 * 60) / 1800) * 1800);
		$soonStart = $now + 12 * 60;
		$main = ['channel' => $channel, 'target' => null];
		$item = function (string $key, string $label, array $row, string $template, ?array $place = null) use ($channel, $cfg, $main, $now, $kind, $sample): array {
			$place ??= $main;
			$html = $this->render($channel, $place, $cfg, $row, $template, $now);
			if ($template === 'countdown' && $row['status'] === 'ended' && $kind === 'event' && !empty($sample['recurring'])) {
				// Beispiel für „Nächstes Mal“ ohne gespeicherte Regel
				$html = $this->fill($channel, $place, $cfg, $row, str_replace('{naechstes}', 'Mi., 14.01., 19:30 Uhr', $this->text($cfg, 'end', $kind)), $now);
			}
			return ['key' => $key, 'label' => $label, 'html' => $html, 'buttons' => self::buttons($this->markup($channel, $place, $cfg, $row, $template))];
		};
		$items = [
			$item('countdown', 'Countdown (2 Tage vorher)', $base + ['starts_at' => $start, 'status' => 'planned'], 'countdown'),
			$item('countdown', 'Countdown (letzte Stunde)', $base + ['starts_at' => $soonStart, 'status' => 'planned'], 'countdown'),
			$item('day', 'Erinnerung am Vortag', $base + ['starts_at' => $start, 'status' => 'planned'], 'day'),
			$item('soon', 'Erinnerung kurz vorher', $base + ['starts_at' => $now + (int)$cfg['soonMinutes'] * 60, 'status' => 'planned'], 'soon'),
			$item('live', $kind === 'event' ? '„Jetzt geht’s los“' : '„Jetzt live“', $base + ['starts_at' => $now, 'status' => 'live', 'started_at' => $now], 'live'),
			$item('end', 'Nach dem Ende', $base + ['starts_at' => $now - 4320, 'status' => 'ended', 'started_at' => $now - 4320, 'ended_at' => $now], 'countdown'),
		];
		// Hinweis in einem weiteren Kanal: gleicher Text, mit Knopf zum Kanal bzw. Livestream
		$targetId = (int)($cfg['targets'][0] ?? 0);
		$target = null;
		if ($targetId > 0) {
			try {
				$target = $this->channels->getById($targetId);
			} catch (\Throwable) {
			}
		}
		$items[] = $item('target', 'In anderen Kanälen', $base + ['starts_at' => $start, 'status' => 'planned'], 'countdown',
			['channel' => $target ?? $channel, 'target' => $targetId > 0 ? $targetId : -1]);
		$items[count($items) - 1]['channelName'] = $target?->getName();
		return $items;
	}
}
