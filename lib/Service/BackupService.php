<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/**
 * Gesamtexport und -import (Serverumzug) sowie regelmäßige Sicherung in die Nextcloud-Dateien.
 */
class BackupService {
	public const FORMAT = 'telegramplaner-export';
	/** Tabellen in Abhängigkeitsreihenfolge */
	private const TABLES = ['tgp_channels', 'tgp_shares', 'tgp_collections', 'tgp_items', 'tgp_series', 'tgp_events', 'tgp_posts',
		'tgp_templates', 'tgp_places', 'tgp_comments', 'tgp_log', 'tgp_polls', 'tgp_verse_history'];
	private const HISTORY = ['tgp_log', 'tgp_polls', 'tgp_verse_history'];
	/** Spalten mit Benutzerkennungen */
	private const USER_COLUMNS = ['user_id', 'updated_by', 'approved_by', 'media_owner', 'actor'];

	public function __construct(
		private IDBConnection $db,
		private ICrypto $crypto,
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private IAppManager $appManager,
		private SettingsService $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Alles exportieren.
	 *
	 * @param string $tokens server (verschlüsselt mit dem Schlüssel dieses Servers), password oder none
	 */
	public function export(string $tokens = 'server', string $password = '', bool $withHistory = true): array {
		if ($tokens === 'password' && mb_strlen($password) < 8) {
			throw new ValidationException('Bitte ein Passwort mit mindestens 8 Zeichen für die Bot-Token angeben.');
		}
		$data = [
			'format' => self::FORMAT,
			'version' => $this->appManager->getAppVersion(Application::APP_ID),
			'exportedAt' => time(),
			'tokens' => $tokens,
			'tables' => [],
			'admin' => array_diff_key($this->settings->getAdminSettings(), ['cron' => 1, 'backup' => 1]),
			'users' => [],
		];
		$users = [];
		foreach (self::TABLES as $table) {
			if (!$withHistory && in_array($table, self::HISTORY, true)) {
				continue;
			}
			$rows = $this->rows($table);
			foreach ($rows as &$row) {
				foreach (self::USER_COLUMNS as $col) {
					if (!empty($row[$col])) {
						$users[$row[$col]] = true;
					}
				}
				if ($table === 'tgp_channels') {
					$row['bot_token'] = $this->exportToken($row['bot_token'] ?? null, $tokens, $password);
				}
			}
			unset($row);
			$data['tables'][$table] = $rows;
		}
		foreach (array_keys($users) as $uid) {
			if ($this->userManager->userExists($uid)) {
				$s = $this->settings->getUserSettings($uid);
				$data['users'][$uid] = ['timezone' => $s['timezone'], 'location' => $s['location']];
			}
		}
		return $data;
	}

	public function exportJson(string $tokens = 'server', string $password = '', bool $withHistory = true): string {
		return (string)json_encode($this->export($tokens, $password, $withHistory), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	/**
	 * Export einlesen und als neue Datensätze anlegen.
	 *
	 * @return array<string,int> Anzahl je Bereich
	 * @throws ValidationException
	 */
	public function import(string $json, string $importingUser, string $password = '', bool $pausePosts = true): array {
		$data = json_decode($json, true);
		if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT) {
			throw new ValidationException('Die Datei ist kein Export des Telegram-Planers.');
		}
		if (($data['tokens'] ?? '') === 'password' && $password === '') {
			throw new ValidationException('Die Bot-Token sind mit einem Passwort geschützt. Bitte das Passwort angeben.');
		}
		$maps = [];
		$counts = [];
		$user = function (?string $uid) use ($importingUser): ?string {
			if ($uid === null || $uid === '') {
				return $uid;
			}
			return $this->userManager->userExists($uid) ? $uid : $importingUser;
		};
		$map = static function (string $table, mixed $id) use (&$maps): ?int {
			if ($id === null || $id === '') {
				return null;
			}
			return $maps[$table][(int)$id] ?? null;
		};

		$this->db->beginTransaction();
		try {
			foreach (self::TABLES as $table) {
				$rows = (array)($data['tables'][$table] ?? []);
				$counts[$table] = 0;
				foreach ($rows as $row) {
					$oldId = (int)($row['id'] ?? 0);
					unset($row['id']);
					foreach (self::USER_COLUMNS as $col) {
						if (array_key_exists($col, $row)) {
							$row[$col] = $user($row[$col]);
						}
					}
					switch ($table) {
						case 'tgp_channels':
							$row['bot_token'] = $this->importToken($row['bot_token'] ?? null, (string)($data['tokens'] ?? 'none'), $password);
							$row['state'] = null;
							break;
						case 'tgp_shares':
						case 'tgp_series':
						case 'tgp_events':
							$row['channel_id'] = $map('tgp_channels', $row['channel_id']);
							if ($row['channel_id'] === null) {
								continue 2;
							}
							if ($table === 'tgp_shares' && ($row['share_type'] ?? '') === 'user' && !$this->userManager->userExists((string)$row['share_with'])) {
								continue 2;
							}
							if ($table === 'tgp_shares' && ($row['share_type'] ?? '') === 'group' && !$this->groupManager->groupExists((string)$row['share_with'])) {
								continue 2;
							}
							break;
						case 'tgp_items':
							$row['collection_id'] = $map('tgp_collections', $row['collection_id']);
							if ($row['collection_id'] === null) {
								continue 2;
							}
							break;
						case 'tgp_posts':
							$row['channel_id'] = $map('tgp_channels', $row['channel_id']);
							$row['verse_collection_id'] = $map('tgp_collections', $row['verse_collection_id'] ?? null);
							$row['pool_collection_id'] = $map('tgp_collections', $row['pool_collection_id'] ?? null);
							$row['series_id'] = $map('tgp_series', $row['series_id'] ?? null);
							$row['event_id'] = $map('tgp_events', $row['event_id'] ?? null);
							$row['rotation'] = null;
							if ($pausePosts) {
								$row['enabled'] = false;
							}
							$options = json_decode((string)($row['options'] ?? ''), true);
							if (is_array($options)) {
								if (!empty($options['verseImage']['backgroundCollectionId'])) {
									$options['verseImage']['backgroundCollectionId'] = $map('tgp_collections', $options['verseImage']['backgroundCollectionId']);
								}
								unset($options['repostOf']);
								$row['options'] = json_encode($options, JSON_UNESCAPED_UNICODE);
							}
							break;
						case 'tgp_comments':
							$row['post_id'] = $map('tgp_posts', $row['post_id']);
							if ($row['post_id'] === null) {
								continue 2;
							}
							break;
						case 'tgp_log':
							$row['post_id'] = $map('tgp_posts', $row['post_id'] ?? null);
							$row['channel_id'] = $map('tgp_channels', $row['channel_id'] ?? null);
							break;
						case 'tgp_polls':
							$row['log_id'] = $map('tgp_log', $row['log_id'] ?? null);
							$row['post_id'] = $map('tgp_posts', $row['post_id'] ?? null);
							$row['channel_id'] = $map('tgp_channels', $row['channel_id'] ?? null);
							break;
						case 'tgp_verse_history':
							$row['collection_id'] = $map('tgp_collections', $row['collection_id']);
							$row['item_id'] = $map('tgp_items', $row['item_id']);
							$row['post_id'] = $map('tgp_posts', $row['post_id'] ?? null);
							if ($row['collection_id'] === null || $row['item_id'] === null) {
								continue 2;
							}
							break;
					}
					$maps[$table][$oldId] = $this->insert($table, $row);
					$counts[$table]++;
				}
			}
			// Folgeposts nachträglich verknüpfen
			foreach ($maps['tgp_posts'] ?? [] as $old => $new) {
				$this->relinkFollow($new, $maps['tgp_posts']);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			if ($e instanceof ValidationException) {
				throw $e;
			}
			throw new ValidationException('Der Import ist fehlgeschlagen: ' . $e->getMessage());
		}
		foreach ((array)($data['users'] ?? []) as $uid => $s) {
			if ($this->userManager->userExists((string)$uid)) {
				try {
					$this->settings->updateUserSettings((string)$uid, ['timezone' => $s['timezone'] ?? '', 'location' => $s['location'] ?? []]);
				} catch (\Throwable) {
				}
			}
		}
		return [
			'channels' => $counts['tgp_channels'] ?? 0,
			'posts' => $counts['tgp_posts'] ?? 0,
			'collections' => $counts['tgp_collections'] ?? 0,
			'templates' => $counts['tgp_templates'] ?? 0,
			'events' => $counts['tgp_events'] ?? 0,
			'log' => $counts['tgp_log'] ?? 0,
			'paused' => $pausePosts,
			'tokensMissing' => ($data['tokens'] ?? '') === 'none',
		];
	}

	/**
	 * Sicherung in den Ordner der Sicherungen schreiben, alte Sicherungen aufräumen.
	 *
	 * @return string Pfad der Datei
	 */
	public function backup(bool $force = false): ?string {
		$cfg = $this->settings->getBackupSettings();
		if (!$force) {
			if (!$cfg['enabled']) {
				return null;
			}
			$minAge = $cfg['interval'] === 'weekly' ? 7 * 86400 - 3600 : 86400 - 3600;
			if (time() - $cfg['lastRun'] < $minAge) {
				return null;
			}
		}
		$userId = $cfg['userId'];
		if ($userId === '' || !$this->userManager->userExists($userId)) {
			$admins = $this->groupManager->get('admin')?->getUsers() ?? [];
			$userId = $admins !== [] ? reset($admins)->getUID() : '';
		}
		if ($userId === '') {
			$this->settings->setBackupResult(time(), '', 'Kein Benutzer für die Sicherung gefunden.');
			return null;
		}
		try {
			$folder = $this->folder($userId, $cfg['folder']);
			$name = 'telegramplaner-' . date('Y-m-d-His') . '.json';
			$folder->newFile($name, $this->exportJson('server', '', true));
			$this->prune($folder, $cfg['keep']);
			$path = rtrim($cfg['folder'], '/') . '/' . $name;
			$this->settings->setBackupResult(time(), $path, '');
			return $path;
		} catch (\Throwable $e) {
			$this->logger->error('Telegram-Planer: Sicherung fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			$this->settings->setBackupResult(time(), '', $e->getMessage());
			return null;
		}
	}

	/**
	 * Export in die Dateien eines Benutzers schreiben.
	 */
	public function saveExport(string $userId, string $tokens, string $password, bool $withHistory): string {
		$folder = $this->folder($userId, '/Telegram-Planer/Export');
		$name = 'telegramplaner-export-' . date('Y-m-d-His') . '.json';
		$folder->newFile($name, $this->exportJson($tokens, $password, $withHistory));
		return '/Telegram-Planer/Export/' . $name;
	}

	/**
	 * @throws ValidationException
	 */
	public function readFile(string $userId, string $path): string {
		try {
			$node = $this->rootFolder->getUserFolder($userId)->get(ltrim($path, '/'));
		} catch (\Throwable) {
			throw new ValidationException('Die Datei wurde nicht gefunden.');
		}
		if (!$node instanceof File) {
			throw new ValidationException('Bitte eine Export-Datei (.json) wählen.');
		}
		return (string)$node->getContent();
	}

	private function folder(string $userId, string $path): Folder {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$path = trim($path, '/');
		$node = $userFolder->nodeExists($path) ? $userFolder->get($path) : $userFolder->newFolder($path);
		if (!$node instanceof Folder) {
			throw new ValidationException('„' . $path . '“ ist kein Ordner.');
		}
		return $node;
	}

	private function prune(Folder $folder, int $keep): void {
		$files = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof File && preg_match('/^telegramplaner-\d{4}-\d{2}-\d{2}-\d{6}\.json$/', $node->getName())) {
				$files[$node->getName()] = $node;
			}
		}
		krsort($files);
		foreach (array_slice($files, $keep) as $old) {
			$old->delete();
		}
	}

	private function exportToken(?string $encrypted, string $mode, string $password): ?string {
		if ($encrypted === null || $encrypted === '' || $mode === 'none') {
			return null;
		}
		if ($mode === 'server') {
			return $encrypted;
		}
		try {
			return $this->crypto->encrypt($this->crypto->decrypt($encrypted), $password);
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * @throws ValidationException
	 */
	private function importToken(?string $value, string $mode, string $password): ?string {
		if ($value === null || $value === '' || $mode === 'none') {
			return null;
		}
		try {
			if ($mode === 'password') {
				return $this->crypto->encrypt($this->crypto->decrypt($value, $password));
			}
			// mit dem Schlüssel des Servers: nur auf demselben Server lesbar
			$this->crypto->decrypt($value);
			return $value;
		} catch (\Throwable) {
			if ($mode === 'password') {
				throw new ValidationException('Das Passwort für die Bot-Token ist falsch.');
			}
			return null;
		}
	}

	private function rows(string $table): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($table)->orderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}

	private function insert(string $table, array $row): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert($table);
		foreach ($row as $col => $value) {
			$qb->setValue($col, $qb->createNamedParameter($value, $value === null ? \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_NULL : (is_bool($value) ? \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL : \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR)));
		}
		$qb->executeStatement();
		return (int)$qb->getLastInsertId();
	}

	private function relinkFollow(int $postId, array $postMap): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'schedule', 'follow_post_id')->from('tgp_posts')->where($qb->expr()->eq('id', $qb->createNamedParameter($postId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if (!$row || $row['follow_post_id'] === null) {
			return;
		}
		$schedule = json_decode((string)$row['schedule'], true) ?: [];
		$new = $postMap[(int)$row['follow_post_id']] ?? null;
		$schedule['afterPostId'] = $new;
		$qb = $this->db->getQueryBuilder();
		$qb->update('tgp_posts')
			->set('follow_post_id', $qb->createNamedParameter($new, $new === null ? \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_NULL : \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
			->set('schedule', $qb->createNamedParameter(json_encode($schedule)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($postId)))
			->executeStatement();
	}
}
