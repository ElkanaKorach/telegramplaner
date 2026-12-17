<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Store;
use OCA\TelegramPlaner\Schedule\Location;
use OCP\IGroupManager;

/**
 * Orte für Platzhalter wie {sonnenuntergang:Jerusalem}: mitgelieferte Orte, Orte der Verwaltung und eigene Orte.
 */
class PlaceService {
	private const TABLE = 'tgp_places';

	/** Mitgelieferte Orte: Name => [Breite, Länge, Zeitzone] */
	public const BUILTIN = [
		'Berlin' => [52.5200, 13.4050, 'Europe/Berlin'],
		'Hamburg' => [53.5511, 9.9937, 'Europe/Berlin'],
		'München' => [48.1372, 11.5755, 'Europe/Berlin'],
		'Köln' => [50.9375, 6.9603, 'Europe/Berlin'],
		'Frankfurt' => [50.1109, 8.6821, 'Europe/Berlin'],
		'Stuttgart' => [48.7758, 9.1829, 'Europe/Berlin'],
		'Düsseldorf' => [51.2277, 6.7735, 'Europe/Berlin'],
		'Leipzig' => [51.3397, 12.3731, 'Europe/Berlin'],
		'Dresden' => [51.0504, 13.7373, 'Europe/Berlin'],
		'Hannover' => [52.3759, 9.7320, 'Europe/Berlin'],
		'Nürnberg' => [49.4521, 11.0767, 'Europe/Berlin'],
		'Bremen' => [53.0793, 8.8017, 'Europe/Berlin'],
		'Kassel' => [51.3127, 9.4797, 'Europe/Berlin'],
		'Wiesbaden' => [50.0782, 8.2398, 'Europe/Berlin'],
		'Mainz' => [49.9929, 8.2473, 'Europe/Berlin'],
		'Gießen' => [50.5841, 8.6784, 'Europe/Berlin'],
		'Wetzlar' => [50.5558, 8.5045, 'Europe/Berlin'],
		'Marburg' => [50.8021, 8.7667, 'Europe/Berlin'],
		'Ehringshausen' => [50.6047, 8.3828, 'Europe/Berlin'],
		'Wien' => [48.2082, 16.3738, 'Europe/Vienna'],
		'Zürich' => [47.3769, 8.5417, 'Europe/Zurich'],
		'Jerusalem' => [31.7780, 35.2354, 'Asia/Jerusalem'],
		'Tel Aviv' => [32.0853, 34.7818, 'Asia/Jerusalem'],
		'Haifa' => [32.7940, 34.9896, 'Asia/Jerusalem'],
		'Tiberias' => [32.7959, 35.5300, 'Asia/Jerusalem'],
		'Beer Sheva' => [31.2520, 34.7915, 'Asia/Jerusalem'],
		'Eilat' => [29.5577, 34.9519, 'Asia/Jerusalem'],
		'London' => [51.5074, -0.1278, 'Europe/London'],
		'Paris' => [48.8566, 2.3522, 'Europe/Paris'],
		'Amsterdam' => [52.3676, 4.9041, 'Europe/Amsterdam'],
		'Kiew' => [50.4501, 30.5234, 'Europe/Kiev'],
		'Moskau' => [55.7558, 37.6173, 'Europe/Moscow'],
		'New York' => [40.7128, -74.0060, 'America/New_York'],
	];

	public function __construct(
		private Store $store,
		private IGroupManager $groupManager,
	) {
	}

	/**
	 * Alle Orte, die der Benutzer verwenden kann.
	 */
	public function list(string $userId): array {
		$rows = $this->store->select(self::TABLE, [], ['name' => 'ASC']);
		$own = [];
		$shared = [];
		foreach ($rows as $r) {
			$entry = [
				'id' => (int)$r['id'],
				'name' => $r['name'],
				'latitude' => (float)$r['latitude'],
				'longitude' => (float)$r['longitude'],
				'timezone' => $r['timezone'] ?: 'Europe/Berlin',
				'scope' => $r['user_id'] === null ? 'all' : 'mine',
			];
			if ($r['user_id'] === null) {
				$shared[] = $entry;
			} elseif ($r['user_id'] === $userId) {
				$own[] = $entry;
			}
		}
		$builtin = [];
		foreach (self::BUILTIN as $name => [$lat, $lon, $tz]) {
			$builtin[] = ['id' => null, 'name' => $name, 'latitude' => $lat, 'longitude' => $lon, 'timezone' => $tz, 'scope' => 'builtin'];
		}
		return array_merge($own, $shared, $builtin);
	}

	/**
	 * @return array{0:Location,1:string}|null Ort und Zeitzone
	 */
	public function find(string $name, ?string $userId): ?array {
		$key = mb_strtolower(trim($name));
		if ($key === '') {
			return null;
		}
		foreach ($this->store->select(self::TABLE) as $r) {
			if (mb_strtolower($r['name']) === $key && ($r['user_id'] === null || $r['user_id'] === $userId)) {
				$loc = Location::fromValues($r['latitude'], $r['longitude'], $r['name']);
				if ($loc !== null) {
					return [$loc, $r['timezone'] ?: 'Europe/Berlin'];
				}
			}
		}
		foreach (self::BUILTIN as $n => [$lat, $lon, $tz]) {
			if (mb_strtolower($n) === $key) {
				return [new Location($lat, $lon, $n), $tz];
			}
		}
		// Koordinaten direkt: {sonnenuntergang:50.6,8.38}
		if (preg_match('/^(-?\d{1,2}(?:\.\d+)?)\s*[;,]\s*(-?\d{1,3}(?:\.\d+)?)$/', $key, $m)) {
			$loc = Location::fromValues($m[1], $m[2]);
			return $loc === null ? null : [$loc, 'UTC'];
		}
		return null;
	}

	/**
	 * @throws ValidationException
	 */
	public function save(string $userId, array $data): array {
		$name = trim((string)($data['name'] ?? ''));
		if ($name === '' || mb_strlen($name) > 120 || preg_match('/[{}:]/', $name)) {
			throw new ValidationException('Bitte einen Namen ohne { } und : angeben.');
		}
		$loc = Location::fromValues(str_replace(',', '.', (string)($data['latitude'] ?? '')), str_replace(',', '.', (string)($data['longitude'] ?? '')));
		if ($loc === null) {
			throw new ValidationException('Bitte gültige Koordinaten angeben (Breite −90 bis 90, Länge −180 bis 180).');
		}
		$tz = (string)($data['timezone'] ?? 'Europe/Berlin');
		try {
			new \DateTimeZone($tz);
		} catch (\Exception) {
			throw new ValidationException('Unbekannte Zeitzone.');
		}
		$forAll = !empty($data['forAll']);
		if ($forAll && !$this->groupManager->isAdmin($userId)) {
			throw new ValidationException('Orte für alle kann nur ein Administrator anlegen.');
		}
		$row = [
			'user_id' => $forAll ? null : $userId,
			'name' => $name,
			'latitude' => (string)round($loc->latitude, 6),
			'longitude' => (string)round($loc->longitude, 6),
			'timezone' => $tz,
		];
		$id = isset($data['id']) ? (int)$data['id'] : 0;
		if ($id > 0) {
			$this->editable($id, $userId);
			$this->store->update(self::TABLE, ['id' => $id], $row);
		} else {
			$id = $this->store->insert(self::TABLE, $row);
		}
		return ['id' => $id] + $row;
	}

	/**
	 * @throws ValidationException
	 */
	public function delete(int $id, string $userId): void {
		$this->editable($id, $userId);
		$this->store->delete(self::TABLE, ['id' => $id]);
	}

	private function editable(int $id, string $userId): array {
		$row = $this->store->one(self::TABLE, ['id' => $id]);
		if ($row === null || ($row['user_id'] !== $userId && !($row['user_id'] === null && $this->groupManager->isAdmin($userId)))) {
			throw new ValidationException('Diesen Ort kannst du nicht ändern.');
		}
		return $row;
	}
}
