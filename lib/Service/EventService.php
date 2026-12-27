<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeZone;
use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Schedule\InvalidScheduleException;
use OCA\TelegramPlaner\Schedule\ScheduleEngine;
use Psr\Log\LoggerInterface;

/**
 * Ereignis-Assistent: eine Veranstaltung einmal eingeben, die App plant Ankündigung, Erinnerung und „heute“,
 * auf Wunsch eine Countdown-Nachricht (auch in weiteren Kanälen).
 *
 * Wiederkehrende Veranstaltungen haben eine Regel wie ein Post-Zeitplan (wöchentlich, monatlich, nach Mondphase,
 * auch relativ zum Sonnenuntergang). starts_at ist immer der nächste Termin; nach seinem Ende rückt die
 * Veranstaltung zum folgenden weiter und nimmt Erinnerungen und Countdown mit.
 */
class EventService {
	private const TABLE = 'tgp_events';
	/** Arten der Wiederholung, die für Veranstaltungen taugen */
	private const RECURRING = ['daily', 'weekly', 'monthly', 'yearly', 'moon'];

	public function __construct(
		private Store $store,
		private PostService $posts,
		private PostMapper $postMapper,
		private AccessService $access,
		private SettingsService $settings,
		private ScheduleEngine $engine,
		private LocationResolver $locations,
		private LivestreamService $streams,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Vorschlag für die Posts eines Ereignisses.
	 */
	public static function defaultStages(bool $hasLocation, bool $hasLink): array {
		$where = $hasLocation ? "\n📍 {ereignis_ort}" : '';
		return [
			['key' => 'week', 'label' => 'Eine Woche vorher', 'enabled' => true, 'daysBefore' => 7, 'time' => '10:00', 'minutesBefore' => null, 'deleteAfter' => 0, 'pin' => false,
				'text' => "📅 <b>In einer Woche: {ereignis}</b>\n{ereignis_datum_lang}, {ereignis_uhrzeit} Uhr" . $where . "\n\n{ereignis_text}"],
			['key' => 'tomorrow', 'label' => 'Am Vortag', 'enabled' => true, 'daysBefore' => 1, 'time' => '18:00', 'minutesBefore' => null, 'deleteAfter' => 0, 'pin' => false,
				'text' => "⏰ <b>Morgen: {ereignis}</b>\num {ereignis_uhrzeit} Uhr" . $where],
			['key' => 'today', 'label' => 'Am Tag selbst', 'enabled' => true, 'daysBefore' => 0, 'time' => '09:00', 'minutesBefore' => null, 'deleteAfter' => 0, 'pin' => false,
				'text' => "🔔 <b>Heute um {ereignis_uhrzeit} Uhr: {ereignis}</b>" . $where],
			['key' => 'soon', 'label' => 'Kurz vorher', 'enabled' => $hasLink, 'daysBefore' => null, 'time' => null, 'minutesBefore' => 15, 'deleteAfter' => 180, 'pin' => false,
				'text' => "🔴 <b>Gleich geht’s los:</b> {ereignis}" . ($hasLink ? "\n{ereignis_link}" : '')],
		];
	}

	public function list(string $userId): array {
		$channelIds = $this->access->channelIds($userId);
		if ($channelIds === []) {
			return [];
		}
		$out = [];
		foreach ($this->store->select(self::TABLE, ['channel_id' => ['in', $channelIds]], ['starts_at' => 'DESC'], 200) as $row) {
			$out[] = $this->format($row, true);
		}
		return $out;
	}

	/**
	 * @throws NotFoundException
	 */
	public function get(int $id, string $userId): array {
		return $this->format($this->row($id, $userId), true, true);
	}

	/**
	 * Ereignis anlegen und seine Posts planen.
	 *
	 * @throws ValidationException
	 */
	public function create(string $userId, array $data): array {
		$values = $this->values($userId, $data, null);
		if (!isset($values['starts_at'])) {
			throw new ValidationException('Bitte Datum und Uhrzeit der Veranstaltung angeben.');
		}
		$id = $this->store->insert(self::TABLE, $values + ['user_id' => $userId, 'created_at' => time(), 'updated_at' => time()]);
		$row = $this->store->one(self::TABLE, ['id' => $id]);
		$created = 0;
		$skipped = [];
		foreach ((array)($data['stages'] ?? []) as $stage) {
			if (empty($stage['enabled'])) {
				continue;
			}
			$spec = $this->spec($stage);
			$at = $this->stageTime($row, $spec);
			// wiederkehrend: Erinnerung, die für den ersten Termin zu spät ist, gilt ab dem nächsten
			$probe = $row;
			for ($i = 0; $at <= time() + 60 && $i < 6; $i++) {
				$next = $this->nextStart($probe, (int)$probe['starts_at']);
				if ($next === null) {
					break;
				}
				$probe['starts_at'] = $next;
				$at = $this->stageTime($probe, $spec);
			}
			if ($at <= time() + 60) {
				$skipped[] = $spec['label'];
				continue;
			}
			$text = trim((string)($stage['text'] ?? ''));
			if ($text === '') {
				continue;
			}
			$tz = new DateTimeZone((string)$row['timezone']);
			$dt = (new \DateTimeImmutable('@' . $at))->setTimezone($tz);
			$post = $this->posts->create($userId, [
				'channelId' => (int)$row['channel_id'],
				'title' => mb_substr($row['title'] . ' – ' . $spec['label'], 0, 255),
				'content' => $text,
				'parseMode' => 'HTML',
				'mediaPath' => $spec['key'] === 'week' ? ($data['mediaPath'] ?? null) : null,
				'mediaFileId' => $spec['key'] === 'week' ? ($data['mediaFileId'] ?? null) : null,
				'pin' => !empty($stage['pin']),
				'eventId' => $id,
				'options' => array_filter(['deleteAfter' => (int)($stage['deleteAfter'] ?? 0) ?: null], static fn ($v) => $v !== null),
				'schedule' => ['type' => 'once', 'timezone' => $tz->getName(), 'timeMode' => 'fixed', 'date' => $dt->format('Y-m-d'), 'time' => $dt->format('H:i')],
			]);
			// Stufe am Post merken, damit spätere Terminänderungen ihn mitnehmen
			$saved = $this->postMapper->findById($post->getId());
			$saved->setOptionsArray($saved->getOptionsArray() + ['eventStage' => $spec]);
			$this->postMapper->update($saved);
			$created++;
		}
		$this->streams->syncEvent($id);
		return $this->format($this->store->one(self::TABLE, ['id' => $id]), true, true) + ['created' => $created, 'skipped' => $skipped];
	}

	/**
	 * Ereignis ändern; die Termine der Posts werden mit verschoben.
	 *
	 * @throws ValidationException|NotFoundException
	 */
	public function update(int $id, string $userId, array $data): array {
		$row = $this->row($id, $userId);
		$values = $this->values($userId, $data + [
			'title' => $row['title'], 'channelId' => $row['channel_id'], 'location' => $row['location'], 'description' => $row['description'], 'link' => $row['link'],
		], $row);
		$this->store->update(self::TABLE, ['id' => $id], $values + ['updated_at' => time()]);
		$row = $this->store->one(self::TABLE, ['id' => $id]);
		$moved = $this->movePosts($row, $userId);
		$this->streams->syncEvent($id);
		return $this->format($row, true, true) + ['moved' => $moved];
	}

	/**
	 * Wiederkehrende Veranstaltungen nach dem Ende eines Termins zum nächsten weiterrücken.
	 */
	public function tickRecurring(int $now): int {
		$done = 0;
		foreach ($this->store->select(self::TABLE, ['recurrence' => ['notnull', null], 'starts_at' => ['<=', $now]], ['starts_at' => 'DESC'], 500) as $row) {
			if ($this->rule($row) === null || (int)$row['starts_at'] + max(5, (int)($row['duration'] ?? 120)) * 60 > $now
				|| (int)$row['starts_at'] < $now - 60 * 86400) {
				continue;
			}
			$next = $this->nextStart($row, $now);
			if ($next === null) {
				continue;
			}
			try {
				$this->store->update(self::TABLE, ['id' => (int)$row['id']], ['starts_at' => $next, 'updated_at' => $now]);
				$fresh = $this->store->one(self::TABLE, ['id' => (int)$row['id']]);
				$this->movePosts($fresh, (string)$row['user_id']);
				$this->streams->syncEvent((int)$row['id'], $now);
				$done++;
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Veranstaltung „' . $row['title'] . '“ nicht weitergerückt: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
		return $done;
	}

	/** Regel einer wiederkehrenden Veranstaltung oder null. */
	private function rule(array $row): ?array {
		$rule = json_decode((string)($row['recurrence'] ?? ''), true);
		return is_array($rule) && in_array($rule['type'] ?? '', self::RECURRING, true) ? $rule : null;
	}

	/** Nächster Termin nach $after (nur bei wiederkehrenden Veranstaltungen). */
	private function nextStart(array $row, int $after): ?int {
		$rule = $this->rule($row);
		if ($rule === null) {
			return null;
		}
		try {
			return $this->engine->next($rule, $after, $this->locations->forChannel((int)$row['channel_id'], (string)$row['user_id']));
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Noch nicht fällige Erinnerungs-Posts auf den aktuellen Termin legen.
	 *
	 * @return int Anzahl verschobener Posts
	 */
	private function movePosts(array $row, string $userId): int {
		$id = (int)$row['id'];
		$moved = 0;
		foreach ($this->postMapper->findByEvent($id) as $post) {
			$spec = $post->option('eventStage');
			if (!is_array($spec)) {
				continue;
			}
			$at = $this->stageTime($row, $spec);
			$tz = new DateTimeZone((string)$row['timezone']);
			$dt = (new \DateTimeImmutable('@' . $at))->setTimezone($tz);
			$schedule = $post->getScheduleArray();
			if (($schedule['date'] ?? '') === $dt->format('Y-m-d') && ($schedule['time'] ?? '') === $dt->format('H:i')) {
				continue;
			}
			if ($at <= time()) {
				continue;
			}
			try {
				$this->posts->update($post->getId(), $userId, [
					'schedule' => ['type' => 'once', 'timezone' => $tz->getName(), 'timeMode' => 'fixed', 'date' => $dt->format('Y-m-d'), 'time' => $dt->format('H:i')],
				]);
				$moved++;
			} catch (\Throwable $e) {
				$this->logger->info('Telegram-Planer: Erinnerung ' . $post->getId() . ' nicht verschoben: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		return $moved;
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function delete(int $id, string $userId, bool $withPosts): void {
		$this->row($id, $userId);
		foreach ($this->postMapper->findByEvent($id) as $post) {
			if ($withPosts) {
				$this->posts->delete($post->getId(), $userId);
			} else {
				$post->setEventId(null);
				$this->postMapper->update($post);
			}
		}
		$this->streams->forgetEvent($id, $withPosts);
		$this->store->delete(self::TABLE, ['id' => $id]);
	}

	/**
	 * @throws ValidationException
	 */
	private function values(string $userId, array $data, ?array $existing): array {
		$title = trim((string)($data['title'] ?? ''));
		if ($title === '') {
			throw new ValidationException('Bitte einen Titel für die Veranstaltung angeben.');
		}
		$channelId = (int)($data['channelId'] ?? 0);
		$role = $this->access->rolesFor($userId)[$channelId] ?? null;
		if (!AccessService::atLeast($role, AccessService::EDITOR)) {
			throw new ValidationException('Bitte einen Kanal wählen, in dem du mitarbeitest.');
		}
		$tzName = (string)($data['timezone'] ?? '') ?: $this->settings->getUserTimezone($userId);
		try {
			$tz = new DateTimeZone($tzName);
		} catch (\Exception) {
			throw new ValidationException('Unbekannte Zeitzone.');
		}
		$values = [
			'title' => mb_substr($title, 0, 255),
			'channel_id' => $channelId,
			'timezone' => $tzName,
			'location' => mb_substr(trim((string)($data['location'] ?? '')), 0, 255),
			'description' => mb_substr(trim((string)($data['description'] ?? '')), 0, 3000),
			'link' => mb_substr(trim((string)($data['link'] ?? '')), 0, 1000),
		];
		if (array_key_exists('duration', $data)) {
			$values['duration'] = max(5, min(1440, (int)$data['duration']));
		}
		$location = $this->locations->forChannel($channelId, $userId);
		if (array_key_exists('recurrence', $data)) {
			$rule = $data['recurrence'];
			if (is_array($rule) && $rule !== []) {
				if (!in_array($rule['type'] ?? '', self::RECURRING, true)) {
					throw new ValidationException('Bitte wählen, wie oft sich die Veranstaltung wiederholt (täglich, wöchentlich, monatlich, jährlich oder nach Mondphase).');
				}
				try {
					$rule = $this->engine->normalize($rule, $tzName, time(), $location);
				} catch (InvalidScheduleException $e) {
					throw new ValidationException($e->getMessage());
				}
				$next = $this->engine->next($rule, time(), $location);
				if ($next === null) {
					throw new ValidationException('Für diese Wiederholung gibt es keinen Termin in der Zukunft. Bitte Beginn oder Ende prüfen.');
				}
				$values['recurrence'] = json_encode($rule, JSON_UNESCAPED_UNICODE);
				$values['timezone'] = (string)($rule['timezone'] ?? $tzName);
				// Laufender Termin bleibt stehen, sonst der nächste
				$keep = $existing !== null && $this->rule($existing) !== null
					&& (int)$existing['starts_at'] + max(5, (int)($existing['duration'] ?? 120)) * 60 > time()
					&& json_decode((string)$existing['recurrence'], true) == $rule;
				$values['starts_at'] = $keep ? (int)$existing['starts_at'] : $next;
			} else {
				$values['recurrence'] = null;
			}
		}
		$recurring = array_key_exists('recurrence', $values) ? !empty($values['recurrence']) : ($existing !== null && $this->rule($existing) !== null);
		if (!$recurring && (isset($data['date']) || isset($data['time']))) {
			$days = CivilDate::parse((string)($data['date'] ?? ''));
			if ($days === null || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', (string)($data['time'] ?? ''), $m)) {
				throw new ValidationException('Bitte Datum und Uhrzeit der Veranstaltung angeben.');
			}
			$values['starts_at'] = CivilDate::localTimestamp($days, (int)$m[1], (int)$m[2], $tz);
		}
		if (array_key_exists('countdown', $data)) {
			$cfg = LivestreamService::normalize($data['countdown'], 'event');
			if ($cfg !== null) {
				$cfg['targets'] = $this->streams->allowedTargets($userId, $channelId, $cfg['targets']);
			}
			$values['countdown'] = $cfg !== null ? json_encode($cfg, JSON_UNESCAPED_UNICODE) : null;
		}
		if ($values['link'] !== '' && !preg_match('#^https?://\S+$#i', $values['link'])) {
			throw new ValidationException('Der Link muss mit https:// beginnen.');
		}
		return $values;
	}

	private function spec(array $stage): array {
		$minutes = isset($stage['minutesBefore']) && $stage['minutesBefore'] !== null && $stage['minutesBefore'] !== '' ? max(0, min(1440, (int)$stage['minutesBefore'])) : null;
		$time = preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', (string)($stage['time'] ?? '')) ? (string)$stage['time'] : '09:00';
		return [
			'key' => preg_replace('/[^a-z0-9_]/', '', (string)($stage['key'] ?? 'stage')) ?: 'stage',
			'label' => mb_substr(trim((string)($stage['label'] ?? 'Erinnerung')), 0, 60),
			'daysBefore' => $minutes === null ? max(0, min(60, (int)($stage['daysBefore'] ?? 0))) : null,
			'time' => $minutes === null ? $time : null,
			'minutesBefore' => $minutes,
		];
	}

	private function stageTime(array $row, array $spec): int {
		$start = (int)$row['starts_at'];
		if ($spec['minutesBefore'] !== null) {
			return $start - $spec['minutesBefore'] * 60;
		}
		$tz = new DateTimeZone((string)$row['timezone']);
		[$h, $m] = array_map('intval', explode(':', (string)$spec['time']));
		$at = CivilDate::localTimestamp(CivilDate::daysOf($start, $tz) - (int)$spec['daysBefore'], $h, $m, $tz);
		// Am Tag selbst nicht nach Beginn erinnern
		return $spec['daysBefore'] === 0 && $at >= $start ? $start - 2 * 3600 : $at;
	}

	/**
	 * @throws NotFoundException
	 */
	private function row(int $id, string $userId): array {
		$row = $this->store->one(self::TABLE, ['id' => $id]);
		if ($row === null || !isset($this->access->rolesFor($userId)[(int)$row['channel_id']])) {
			throw new NotFoundException('Veranstaltung nicht gefunden.');
		}
		return $row;
	}

	private function format(array $row, bool $withPosts, bool $withStreams = false): array {
		$tz = new DateTimeZone((string)($row['timezone'] ?: 'Europe/Berlin'));
		$dt = (new \DateTimeImmutable('@' . (int)$row['starts_at']))->setTimezone($tz);
		$out = [
			'id' => (int)$row['id'],
			'title' => $row['title'],
			'channelId' => (int)$row['channel_id'],
			'startsAt' => (int)$row['starts_at'],
			'date' => $dt->format('Y-m-d'),
			'time' => $dt->format('H:i'),
			'timezone' => $tz->getName(),
			'location' => (string)$row['location'],
			'description' => (string)$row['description'],
			'link' => (string)$row['link'],
			'ownerId' => $row['user_id'],
			'ownerName' => $this->access->displayName($row['user_id']),
			'duration' => max(5, (int)($row['duration'] ?? 120)),
			'recurrence' => $this->rule($row),
			'recurrenceSummary' => null,
			'countdown' => null,
		];
		$rule = $this->rule($row);
		if ($rule !== null) {
			try {
				$out['recurrenceSummary'] = $this->engine->summary($rule);
			} catch (\Throwable) {
			}
		}
		$cfg = json_decode((string)($row['countdown'] ?? ''), true);
		if (is_array($cfg)) {
			$out['countdown'] = LivestreamService::withDefaults($cfg, 'event');
		}
		if ($withStreams) {
			$out['streams'] = $this->streams->forEvent((int)$row['id']);
		}
		if ($withPosts) {
			$out['posts'] = array_map(static fn ($p) => [
				'id' => $p->getId(),
				'title' => $p->getTitle(),
				'nextRun' => $p->getNextRun(),
				'lastRun' => $p->getLastRun(),
				'enabled' => (bool)$p->getEnabled(),
				'approval' => $p->getApproval(),
			], $this->postMapper->findByEvent((int)$row['id']));
		}
		return $out;
	}
}
