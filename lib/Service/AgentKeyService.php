<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\Store;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;

/**
 * Zugänge für Agenten verwalten: Jeder Zugang gehört einer Person, handelt in ihrem Namen und kann nie mehr
 * als sie selbst. Darüber hinaus begrenzen ihn Berechtigungen, Kanäle, IP-Adressen, Ablaufdatum und Mengen.
 * Der Schlüssel wird nur einmal angezeigt; gespeichert wird allein sein SHA-256-Wert.
 */
class AgentKeyService {
	public const KEYS = 'tgp_agent_keys';
	public const LOG = 'tgp_agent_log';
	public const PREFIX = 'tgpa_';
	public const TOKEN_PATTERN = '/^tgpa_([a-z0-9]{12})_([A-Za-z0-9_-]{43})$/';

	/** Berechtigungen mit Beschreibung; „risk“ = kann ohne menschliche Prüfung etwas im Kanal veröffentlichen */
	public const SCOPES = [
		'read' => ['label' => 'Lesen', 'help' => 'Posts, Termine, Sammlungen und den Verlauf der freigegebenen Kanäle ansehen.', 'risk' => false],
		'draft' => ['label' => 'Entwürfe anlegen', 'help' => 'Posts als Entwurf anlegen und eigene Entwürfe ändern. Ein Entwurf wird nie gesendet, bis ein Mensch ihn aktiviert.', 'risk' => false],
		'submit' => ['label' => 'Zur Prüfung einreichen', 'help' => 'Eigene Entwürfe einreichen. In Kanälen mit Freigabe wird um Freigabe gebeten, sonst werden die Verantwortlichen benachrichtigt.', 'risk' => false],
		'media' => ['label' => 'Dateien hochladen', 'help' => 'Bilder und Dateien in den eigenen Ordner des Agenten hochladen und an Posts hängen.', 'risk' => false],
		'delete' => ['label' => 'Eigene Posts löschen', 'help' => 'Posts, die dieser Agent angelegt hat, in den Papierkorb legen.', 'risk' => false],
		'schedule' => ['label' => 'Direkt planen', 'help' => 'Posts gleich aktiv planen. In Kanälen ohne Freigabe werden sie zum Termin gesendet, ohne dass ein Mensch sie geprüft hat.', 'risk' => true],
		'send' => ['label' => 'Sofort senden', 'help' => 'Eigene Posts sofort senden. Wartet ein Post auf Freigabe, wird er nicht gesendet.', 'risk' => true],
	];
	/** Berechtigungen, die in einen Kanal schreiben */
	public const WRITE_SCOPES = ['draft', 'submit', 'schedule', 'send', 'delete', 'media'];

	private const DEFAULT_DAYS = 90;

	public function __construct(
		private Store $store,
		private IConfig $config,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private ISecureRandom $random,
		private AccessService $access,
		private ChannelService $channels,
	) {
	}

	// ---------- Einstellungen der Verwaltung ----------

	public function settings(): array {
		$groups = json_decode($this->config->getAppValue(Application::APP_ID, 'agent_groups', '[]'), true);
		$scopes = json_decode($this->config->getAppValue(Application::APP_ID, 'agent_scopes', ''), true);
		return [
			'enabled' => $this->config->getAppValue(Application::APP_ID, 'agent_enabled', 'no') === 'yes',
			'groups' => is_array($groups) ? array_values(array_filter($groups, 'is_string')) : [],
			'scopes' => is_array($scopes) ? array_values(array_intersect(array_keys(self::SCOPES), $scopes)) : array_keys(self::SCOPES),
			'requireHttps' => $this->config->getAppValue(Application::APP_ID, 'agent_https', 'yes') !== 'no',
			'maxDays' => max(0, (int)$this->config->getAppValue(Application::APP_ID, 'agent_max_days', '365')),
		];
	}

	/**
	 * @throws ValidationException
	 */
	public function saveSettings(array $data): array {
		if (array_key_exists('enabled', $data)) {
			$this->config->setAppValue(Application::APP_ID, 'agent_enabled', !empty($data['enabled']) ? 'yes' : 'no');
		}
		if (array_key_exists('groups', $data)) {
			$groups = [];
			foreach ((array)$data['groups'] as $gid) {
				$gid = (string)$gid;
				if ($gid === '' || !$this->groupManager->groupExists($gid)) {
					throw new ValidationException('Die Gruppe „' . $gid . '“ gibt es nicht.');
				}
				$groups[$gid] = true;
			}
			$this->config->setAppValue(Application::APP_ID, 'agent_groups', json_encode(array_keys($groups)));
		}
		if (array_key_exists('scopes', $data)) {
			$scopes = array_values(array_intersect(array_keys(self::SCOPES), array_map('strval', (array)$data['scopes'])));
			$this->config->setAppValue(Application::APP_ID, 'agent_scopes', json_encode($scopes));
		}
		if (array_key_exists('requireHttps', $data)) {
			$this->config->setAppValue(Application::APP_ID, 'agent_https', !empty($data['requireHttps']) ? 'yes' : 'no');
		}
		if (array_key_exists('maxDays', $data)) {
			$days = (int)$data['maxDays'];
			if ($days < 0 || $days > 3650) {
				throw new ValidationException('Die längste Gültigkeit muss zwischen 0 (unbegrenzt) und 3650 Tagen liegen.');
			}
			$this->config->setAppValue(Application::APP_ID, 'agent_max_days', (string)$days);
		}
		return $this->settings();
	}

	/**
	 * Darf diese Person Agenten-Zugänge haben (und dürfen ihre Zugänge arbeiten)?
	 */
	public function mayUse(string $userId): bool {
		$settings = $this->settings();
		if (!$settings['enabled']) {
			return false;
		}
		$user = $this->userManager->get($userId);
		if ($user === null || !$user->isEnabled()) {
			return false;
		}
		if ($this->groupManager->isAdmin($userId)) {
			return true;
		}
		foreach ($settings['groups'] as $gid) {
			if ($this->groupManager->isInGroup($userId, $gid)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Was die Oberfläche zum Anlegen braucht.
	 */
	public function overview(string $userId): array {
		$settings = $this->settings();
		$scopes = [];
		foreach (self::SCOPES as $id => $s) {
			$scopes[] = ['id' => $id, 'allowed' => in_array($id, $settings['scopes'], true)] + $s;
		}
		$channels = [];
		foreach ($this->access->rolesFor($userId) as $cid => $role) {
			try {
				$channels[] = ['id' => $cid, 'name' => $this->channels->getById($cid)->getName(), 'role' => $role,
					'canWrite' => AccessService::atLeast($role, AccessService::EDITOR)];
			} catch (NotFoundException) {
			}
		}
		usort($channels, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
		return [
			'enabled' => $settings['enabled'],
			'allowed' => $this->mayUse($userId),
			'requireHttps' => $settings['requireHttps'],
			'maxDays' => $settings['maxDays'],
			'defaultDays' => $settings['maxDays'] === 0 ? self::DEFAULT_DAYS : min(self::DEFAULT_DAYS, $settings['maxDays']),
			'scopes' => $scopes,
			'channels' => $channels,
			'keys' => $this->mayUse($userId) || $this->list($userId) !== [] ? $this->list($userId) : [],
		];
	}

	// ---------- Zugänge der Person ----------

	public function list(string $userId): array {
		$rows = $this->store->select(self::KEYS, ['user_id' => $userId], ['created_at' => 'DESC']);
		return array_map(fn ($r) => $this->serialize($r), $rows);
	}

	/**
	 * @return array{key: array, token: string}
	 * @throws ValidationException
	 */
	public function create(string $userId, array $data): array {
		if (!$this->mayUse($userId)) {
			throw new ValidationException('Du darfst keine Agenten-Zugänge anlegen. Die Verwaltung schaltet das in den Einstellungen frei.');
		}
		if ($this->store->count(self::KEYS, ['user_id' => $userId]) >= 25) {
			throw new ValidationException('Höchstens 25 Agenten-Zugänge pro Person.');
		}
		$values = $this->validate($userId, $data, null);
		[$keyId, $secret] = $this->newSecret();
		$now = time();
		$id = $this->store->insert(self::KEYS, $values + [
			'user_id' => $userId,
			'key_id' => $keyId,
			'secret_hash' => hash('sha256', $secret),
			'created_at' => $now,
			'updated_at' => $now,
		]);
		return ['key' => $this->serialize($this->store->one(self::KEYS, ['id' => $id])), 'token' => self::PREFIX . $keyId . '_' . $secret];
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function update(string $userId, int $id, array $data): array {
		$row = $this->own($userId, $id);
		if (!$this->mayUse($userId) && !empty($data['enabled'])) {
			throw new ValidationException('Du darfst keine Agenten-Zugänge einschalten.');
		}
		$values = $this->validate($userId, $data, $row);
		$values['updated_at'] = time();
		$this->store->update(self::KEYS, ['id' => $id], $values);
		return $this->serialize($this->store->one(self::KEYS, ['id' => $id]));
	}

	/**
	 * Neuen Schlüssel erzeugen; der alte gilt sofort nicht mehr.
	 *
	 * @throws ValidationException|NotFoundException
	 */
	public function regenerate(string $userId, int $id): array {
		$this->own($userId, $id);
		if (!$this->mayUse($userId)) {
			throw new ValidationException('Du darfst keine Agenten-Zugänge anlegen.');
		}
		[$keyId, $secret] = $this->newSecret();
		$this->store->update(self::KEYS, ['id' => $id], ['key_id' => $keyId, 'secret_hash' => hash('sha256', $secret), 'updated_at' => time()]);
		return ['key' => $this->serialize($this->store->one(self::KEYS, ['id' => $id])), 'token' => self::PREFIX . $keyId . '_' . $secret];
	}

	/**
	 * @throws NotFoundException
	 */
	public function delete(string $userId, int $id): void {
		$this->own($userId, $id);
		$this->remove($id);
	}

	/**
	 * Letzte Zugriffe eines Zugangs.
	 *
	 * @throws NotFoundException
	 */
	public function log(string $userId, int $id, int $limit = 100): array {
		$row = $this->groupManager->isAdmin($userId) ? $this->store->one(self::KEYS, ['id' => $id]) : $this->own($userId, $id);
		if ($row === null) {
			throw new NotFoundException('Zugang nicht gefunden.');
		}
		return array_map(static fn ($r) => [
			'at' => (int)$r['at'],
			'method' => $r['method'],
			'action' => $r['action'],
			'status' => (int)$r['status'],
			'ip' => $r['ip'],
			'postId' => $r['post_id'] !== null ? (int)$r['post_id'] : null,
			'detail' => $r['detail'],
		], $this->store->select(self::LOG, ['agent_id' => $id], ['at' => 'DESC', 'id' => 'DESC'], max(1, min(500, $limit))));
	}

	// ---------- Verwaltung ----------

	public function adminList(): array {
		$out = [];
		foreach ($this->store->select(self::KEYS, [], ['created_at' => 'DESC']) as $r) {
			$out[] = $this->serialize($r) + ['owner' => $r['user_id'], 'ownerName' => $this->access->displayName($r['user_id'])];
		}
		return $out;
	}

	public function adminGroups(): array {
		$out = [];
		foreach ($this->groupManager->search('', 500) as $g) {
			$out[] = ['id' => $g->getGID(), 'name' => $g->getDisplayName()];
		}
		usort($out, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
		return $out;
	}

	/**
	 * @throws NotFoundException
	 */
	public function adminDelete(int $id): void {
		if ($this->store->one(self::KEYS, ['id' => $id]) === null) {
			throw new NotFoundException('Zugang nicht gefunden.');
		}
		$this->remove($id);
	}

	public function deleteForUser(string $userId): void {
		foreach ($this->store->select(self::KEYS, ['user_id' => $userId]) as $r) {
			$this->remove((int)$r['id']);
		}
	}

	/**
	 * Protokoll nach 90 Tagen löschen.
	 */
	public function purge(): int {
		return $this->store->delete(self::LOG, ['at' => ['<', time() - 90 * 86400]]);
	}

	// ---------- Hilfen ----------

	public function serialize(array $r): array {
		$settings = $this->settings();
		$scopes = $this->decodeList($r['scopes']);
		$channelIds = array_map('intval', $this->decodeList($r['channel_ids']));
		$channels = [];
		foreach ($channelIds as $cid) {
			try {
				$channels[] = ['id' => $cid, 'name' => $this->channels->getById($cid)->getName()];
			} catch (NotFoundException) {
				$channels[] = ['id' => $cid, 'name' => 'Gelöschter Kanal'];
			}
		}
		$expires = $r['expires_at'] !== null ? (int)$r['expires_at'] : null;
		return [
			'id' => (int)$r['id'],
			'name' => (string)$r['name'],
			'prefix' => self::PREFIX . $r['key_id'] . '_…',
			'scopes' => $scopes,
			'effectiveScopes' => array_values(array_intersect($scopes, $settings['scopes'])),
			'channelIds' => $channelIds,
			'channels' => $channels,
			'ipAllow' => $this->decodeList($r['ip_allow']),
			'mediaFolder' => (string)($r['media_folder'] ?? ''),
			'rateLimit' => (int)$r['rate_limit'],
			'dailyLimit' => (int)$r['daily_limit'],
			'enabled' => (bool)$r['enabled'],
			'expiresAt' => $expires,
			'expired' => $expires !== null && $expires < time(),
			'createdAt' => (int)$r['created_at'],
			'lastUsedAt' => $r['last_used_at'] !== null ? (int)$r['last_used_at'] : null,
			'lastIp' => $r['last_ip'],
		];
	}

	public function decodeList(?string $json): array {
		$v = json_decode((string)$json, true);
		return is_array($v) ? array_values($v) : [];
	}

	/**
	 * Passt eine IP-Adresse zu einem Eintrag (einzelne Adresse oder Bereich wie 192.168.178.0/24)?
	 */
	public static function ipMatches(string $ip, string $rule): bool {
		$rule = trim($rule);
		if (!str_contains($rule, '/')) {
			$a = @inet_pton($ip);
			$b = @inet_pton($rule);
			return $a !== false && $b !== false && $a === $b;
		}
		[$net, $bits] = explode('/', $rule, 2);
		$ipBin = @inet_pton($ip);
		$netBin = @inet_pton($net);
		if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin) || !ctype_digit($bits)) {
			return false;
		}
		$bits = (int)$bits;
		if ($bits > strlen($ipBin) * 8) {
			return false;
		}
		$bytes = intdiv($bits, 8);
		if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
			return false;
		}
		$rest = $bits % 8;
		if ($rest === 0) {
			return true;
		}
		$mask = (0xff << (8 - $rest)) & 0xff;
		return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
	}

	private function remove(int $id): void {
		$this->store->delete(self::LOG, ['agent_id' => $id]);
		$this->store->delete(self::KEYS, ['id' => $id]);
	}

	/**
	 * @throws NotFoundException
	 */
	private function own(string $userId, int $id): array {
		$row = $this->store->one(self::KEYS, ['id' => $id, 'user_id' => $userId]);
		if ($row === null) {
			throw new NotFoundException('Zugang nicht gefunden.');
		}
		return $row;
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private function newSecret(): array {
		do {
			$keyId = $this->random->generate(12, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
		} while ($this->store->one(self::KEYS, ['key_id' => $keyId]) !== null);
		$secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		return [$keyId, $secret];
	}

	/**
	 * Eingaben prüfen. Beim Ändern bleiben fehlende Felder, wie sie sind.
	 *
	 * @throws ValidationException
	 */
	private function validate(string $userId, array $d, ?array $row): array {
		$settings = $this->settings();
		$out = [];

		if ($row === null || array_key_exists('name', $d)) {
			$name = trim(preg_replace('/\s+/u', ' ', (string)($d['name'] ?? '')));
			if ($name === '' || mb_strlen($name) > 100) {
				throw new ValidationException('Bitte einen Namen für den Agenten angeben (höchstens 100 Zeichen).');
			}
			$out['name'] = $name;
		}

		$scopes = $row !== null ? $this->decodeList($row['scopes']) : [];
		if ($row === null || array_key_exists('scopes', $d)) {
			$scopes = array_values(array_intersect(array_keys(self::SCOPES), array_map('strval', (array)($d['scopes'] ?? []))));
			if ($scopes === []) {
				throw new ValidationException('Bitte mindestens eine Berechtigung auswählen.');
			}
			$forbidden = array_diff($scopes, $settings['scopes']);
			if ($forbidden !== []) {
				throw new ValidationException('Diese Berechtigung hat die Verwaltung für Agenten gesperrt: ' . implode(', ', array_map(static fn ($s) => self::SCOPES[$s]['label'], $forbidden)) . '.');
			}
			$out['scopes'] = json_encode($scopes);
		}

		if ($row === null || array_key_exists('channelIds', $d) || array_key_exists('scopes', $d)) {
			$ids = array_key_exists('channelIds', $d) ? (array)$d['channelIds'] : ($row !== null ? $this->decodeList($row['channel_ids']) : []);
			$ids = array_values(array_unique(array_map('intval', $ids)));
			if ($ids === []) {
				throw new ValidationException('Bitte mindestens einen Kanal auswählen, in dem der Agent arbeiten darf.');
			}
			$roles = $this->access->rolesFor($userId);
			$writes = array_intersect($scopes, self::WRITE_SCOPES) !== [];
			foreach ($ids as $cid) {
				if (!isset($roles[$cid])) {
					throw new ValidationException('Einer der Kanäle ist für dich nicht freigegeben.');
				}
				if ($writes && !AccessService::atLeast($roles[$cid], AccessService::EDITOR)) {
					throw new ValidationException('In einem der Kanäle darfst du selbst keine Posts anlegen – also auch dein Agent nicht.');
				}
			}
			$out['channel_ids'] = json_encode($ids);
		}

		if ($row === null || array_key_exists('ipAllow', $d)) {
			$lines = is_array($d['ipAllow'] ?? null) ? $d['ipAllow'] : preg_split('/[\s,;]+/', (string)($d['ipAllow'] ?? ''));
			$rules = [];
			foreach ($lines as $line) {
				$line = trim((string)$line);
				if ($line === '') {
					continue;
				}
				if (!$this->validIpRule($line)) {
					throw new ValidationException('„' . $line . '“ ist keine gültige IP-Adresse und kein Bereich wie 192.168.178.0/24.');
				}
				$rules[$line] = true;
			}
			if (count($rules) > 50) {
				throw new ValidationException('Höchstens 50 IP-Einträge.');
			}
			$out['ip_allow'] = $rules === [] ? null : json_encode(array_keys($rules));
		}

		if ($row === null || array_key_exists('expiresAt', $d)) {
			$raw = $d['expiresAt'] ?? null;
			if ($raw === null || $raw === '') {
				if ($settings['maxDays'] > 0) {
					throw new ValidationException(sprintf('Bitte ein Ablaufdatum angeben (höchstens %d Tage).', $settings['maxDays']));
				}
				$out['expires_at'] = null;
			} else {
				$date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$raw, new \DateTimeZone('UTC'));
				if ($date === false) {
					throw new ValidationException('Bitte ein gültiges Ablaufdatum angeben.');
				}
				$expires = $date->getTimestamp() + 86399;
				if ($expires < time()) {
					throw new ValidationException('Das Ablaufdatum liegt in der Vergangenheit.');
				}
				if ($settings['maxDays'] > 0 && $expires > time() + ($settings['maxDays'] + 1) * 86400) {
					throw new ValidationException(sprintf('Ein Zugang darf höchstens %d Tage gelten.', $settings['maxDays']));
				}
				$out['expires_at'] = $expires;
			}
		}

		if ($row === null || array_key_exists('rateLimit', $d)) {
			$rate = (int)($d['rateLimit'] ?? 30);
			if ($rate < 1 || $rate > 600) {
				throw new ValidationException('Anfragen pro Minute: 1 bis 600.');
			}
			$out['rate_limit'] = $rate;
		}
		if ($row === null || array_key_exists('dailyLimit', $d)) {
			$daily = (int)($d['dailyLimit'] ?? 50);
			if ($daily < 1 || $daily > 1000) {
				throw new ValidationException('Neue Posts pro Tag: 1 bis 1000.');
			}
			$out['daily_limit'] = $daily;
		}

		if ($row === null || array_key_exists('mediaFolder', $d) || array_key_exists('name', $d)) {
			$folder = trim((string)($d['mediaFolder'] ?? ($row['media_folder'] ?? '')));
			if ($folder === '') {
				$folder = '/Telegram-Planer/Agenten/' . $this->safeName($out['name'] ?? (string)$row['name']);
			}
			$out['media_folder'] = $this->normalizeFolder($folder);
		}

		if (array_key_exists('enabled', $d)) {
			$out['enabled'] = !empty($d['enabled']) ? 1 : 0;
		}
		return $out;
	}

	private function validIpRule(string $rule): bool {
		if (str_contains($rule, '/')) {
			[$net, $bits] = explode('/', $rule, 2);
			$bin = @inet_pton($net);
			return $bin !== false && ctype_digit($bits) && (int)$bits <= strlen($bin) * 8;
		}
		return @inet_pton($rule) !== false;
	}

	private function safeName(string $name): string {
		$name = preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $name) ?? '';
		$name = trim($name, " .");
		return $name !== '' ? mb_substr($name, 0, 60) : 'Agent';
	}

	/**
	 * @throws ValidationException
	 */
	public function normalizeFolder(string $folder): string {
		$folder = '/' . trim(str_replace('\\', '/', $folder), '/');
		foreach (explode('/', $folder) as $part) {
			if ($part === '..' || $part === '.') {
				throw new ValidationException('Der Ordner darf keine Teile wie „..“ enthalten.');
			}
		}
		if ($folder === '/' || mb_strlen($folder) > 400) {
			throw new ValidationException('Bitte einen eigenen Ordner für die Dateien des Agenten angeben.');
		}
		return $folder;
	}
}
