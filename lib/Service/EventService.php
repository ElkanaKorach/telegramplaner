<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use DateTimeZone;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Schedule\CivilDate;

/**
 * Ereignis-Assistent: eine Veranstaltung einmal eingeben, die App plant Ankündigung, Erinnerung und „heute“.
 */
class EventService {
	private const TABLE = 'tgp_events';

	public function __construct(
		private Store $store,
		private PostService $posts,
		private PostMapper $postMapper,
		private AccessService $access,
		private SettingsService $settings,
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
		return $this->format($this->row($id, $userId), true);
	}

	/**
	 * Ereignis anlegen und seine Posts planen.
	 *
	 * @throws ValidationException
	 */
	public function create(string $userId, array $data): array {
		$values = $this->values($userId, $data);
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
		return $this->format($this->store->one(self::TABLE, ['id' => $id]), true) + ['created' => $created, 'skipped' => $skipped];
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
		]);
		$this->store->update(self::TABLE, ['id' => $id], $values + ['updated_at' => time()]);
		$row = $this->store->one(self::TABLE, ['id' => $id]);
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
			$this->posts->update($post->getId(), $userId, [
				'schedule' => ['type' => 'once', 'timezone' => $tz->getName(), 'timeMode' => 'fixed', 'date' => $dt->format('Y-m-d'), 'time' => $dt->format('H:i')],
			]);
			$moved++;
		}
		return $this->format($row, true) + ['moved' => $moved];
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
		$this->store->delete(self::TABLE, ['id' => $id]);
	}

	/**
	 * @throws ValidationException
	 */
	private function values(string $userId, array $data): array {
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
		if (isset($data['date']) || isset($data['time'])) {
			$days = CivilDate::parse((string)($data['date'] ?? ''));
			if ($days === null || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', (string)($data['time'] ?? ''), $m)) {
				throw new ValidationException('Bitte Datum und Uhrzeit der Veranstaltung angeben.');
			}
			$values['starts_at'] = CivilDate::localTimestamp($days, (int)$m[1], (int)$m[2], $tz);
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

	private function format(array $row, bool $withPosts): array {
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
		];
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
