<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Schedule\Location;
use OCP\IAppConfig;
use OCP\IConfig;

class SettingsService {
	public const DEFAULT_API_BASE = 'https://api.telegram.org';

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
	) {
	}

	/**
	 * Benutzerwerte über IConfig: funktioniert von Nextcloud 29 bis 35.
	 */
	private function userValue(string $userId, string $app, string $key): string {
		return (string)$this->config->getUserValue($userId, $app, $key, '');
	}

	private function setUserValue(string $userId, string $key, string $value): void {
		if ($value === '') {
			$this->config->deleteUserValue($userId, Application::APP_ID, $key);
		} else {
			$this->config->setUserValue($userId, Application::APP_ID, $key, $value);
		}
	}

	// ---- Administration ------------------------------------------------------

	public function getCatchupMinutes(): int {
		return max(0, $this->appConfig->getValueInt(Application::APP_ID, 'catchup_minutes', 180));
	}

	public function getLogRetentionDays(): int {
		return max(1, $this->appConfig->getValueInt(Application::APP_ID, 'log_retention_days', 180));
	}

	public function getMaxRetries(): int {
		return min(10, max(0, $this->appConfig->getValueInt(Application::APP_ID, 'max_retries', 3)));
	}

	public function getApiBase(): string {
		$base = trim($this->appConfig->getValueString(Application::APP_ID, 'api_base', self::DEFAULT_API_BASE));
		return $base !== '' ? $base : self::DEFAULT_API_BASE;
	}

	public function isCustomApiBase(): bool {
		return rtrim($this->getApiBase(), '/') !== self::DEFAULT_API_BASE;
	}

	public function getDefaultLocation(): ?Location {
		return Location::fromValues(
			$this->appConfig->getValueString(Application::APP_ID, 'default_lat', ''),
			$this->appConfig->getValueString(Application::APP_ID, 'default_lon', ''),
			$this->appConfig->getValueString(Application::APP_ID, 'default_location_name', ''),
		);
	}

	public function getAdminSettings(): array {
		$loc = $this->getDefaultLocation();
		return [
			'catchupMinutes' => $this->getCatchupMinutes(),
			'logRetentionDays' => $this->getLogRetentionDays(),
			'maxRetries' => $this->getMaxRetries(),
			'apiBase' => $this->getApiBase(),
			'defaultLocation' => [
				'name' => $loc?->name ?? '',
				'latitude' => $loc?->latitude,
				'longitude' => $loc?->longitude,
			],
			'cron' => $this->getCronStatus(),
			'languageToolUrl' => $this->getLanguageToolUrl(),
			'backup' => $this->getBackupSettings(),
		];
	}

	public function getLanguageToolUrl(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'languagetool_url', '');
	}

	/**
	 * @return array{enabled:bool,userId:string,folder:string,interval:string,keep:int,tokens:bool,lastRun:int,lastFile:string,lastError:string}
	 */
	public function getBackupSettings(): array {
		return [
			'enabled' => $this->appConfig->getValueString(Application::APP_ID, 'backup_enabled', '0') === '1',
			'userId' => $this->appConfig->getValueString(Application::APP_ID, 'backup_user', ''),
			'folder' => $this->appConfig->getValueString(Application::APP_ID, 'backup_folder', '/Telegram-Planer/Sicherungen'),
			'interval' => $this->appConfig->getValueString(Application::APP_ID, 'backup_interval', 'daily'),
			'keep' => (int)$this->appConfig->getValueString(Application::APP_ID, 'backup_keep', '14'),
			'lastRun' => (int)$this->appConfig->getValueString(Application::APP_ID, 'backup_last_run', '0'),
			'lastFile' => $this->appConfig->getValueString(Application::APP_ID, 'backup_last_file', ''),
			'lastError' => $this->appConfig->getValueString(Application::APP_ID, 'backup_last_error', ''),
		];
	}

	public function setBackupResult(int $time, string $file, string $error): void {
		$this->appConfig->setValueString(Application::APP_ID, 'backup_last_run', (string)$time);
		$this->appConfig->setValueString(Application::APP_ID, 'backup_last_file', $file);
		$this->appConfig->setValueString(Application::APP_ID, 'backup_last_error', mb_substr($error, 0, 500));
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function updateAdminSettings(array $data): void {
		if (array_key_exists('catchupMinutes', $data)) {
			$v = (int)$data['catchupMinutes'];
			if ($v < 0 || $v > 10080) {
				throw new \InvalidArgumentException('Das Nachholfenster muss zwischen 0 und 10080 Minuten liegen.');
			}
			$this->appConfig->setValueInt(Application::APP_ID, 'catchup_minutes', $v);
		}
		if (array_key_exists('logRetentionDays', $data)) {
			$v = (int)$data['logRetentionDays'];
			if ($v < 1 || $v > 3650) {
				throw new \InvalidArgumentException('Die Aufbewahrung muss zwischen 1 und 3650 Tagen liegen.');
			}
			$this->appConfig->setValueInt(Application::APP_ID, 'log_retention_days', $v);
		}
		if (array_key_exists('maxRetries', $data)) {
			$v = (int)$data['maxRetries'];
			if ($v < 0 || $v > 10) {
				throw new \InvalidArgumentException('Die Zahl der Wiederholversuche muss zwischen 0 und 10 liegen.');
			}
			$this->appConfig->setValueInt(Application::APP_ID, 'max_retries', $v);
		}
		if (array_key_exists('apiBase', $data)) {
			$v = rtrim(trim((string)$data['apiBase']), '/');
			if ($v === '') {
				$v = self::DEFAULT_API_BASE;
			}
			if (!preg_match('#^https?://[^\s/]+(:\d+)?(/[^\s]*)?$#', $v)) {
				throw new \InvalidArgumentException('Die API-Adresse muss mit http:// oder https:// beginnen.');
			}
			$this->appConfig->setValueString(Application::APP_ID, 'api_base', $v);
		}
		if (array_key_exists('languageToolUrl', $data)) {
			$v = rtrim(trim((string)$data['languageToolUrl']), '/');
			if ($v !== '' && !preg_match('#^https?://[^\s/]+(:\d+)?(/[^\s]*)?$#', $v)) {
				throw new \InvalidArgumentException('Die LanguageTool-Adresse muss mit http:// oder https:// beginnen.');
			}
			$this->appConfig->setValueString(Application::APP_ID, 'languagetool_url', $v);
		}
		if (array_key_exists('backup', $data) && is_array($data['backup'])) {
			$b = $data['backup'];
			$interval = (string)($b['interval'] ?? 'daily');
			if (!in_array($interval, ['daily', 'weekly'], true)) {
				throw new \InvalidArgumentException('Unbekannter Rhythmus für die Sicherung.');
			}
			$folder = '/' . trim((string)($b['folder'] ?? ''), '/');
			if ($folder === '/' || str_contains($folder, '..')) {
				throw new \InvalidArgumentException('Bitte einen Ordner für die Sicherungen wählen.');
			}
			$keep = (int)($b['keep'] ?? 14);
			if ($keep < 1 || $keep > 365) {
				throw new \InvalidArgumentException('Es müssen zwischen 1 und 365 Sicherungen aufbewahrt werden.');
			}
			$this->appConfig->setValueString(Application::APP_ID, 'backup_enabled', !empty($b['enabled']) ? '1' : '0');
			$this->appConfig->setValueString(Application::APP_ID, 'backup_folder', $folder);
			$this->appConfig->setValueString(Application::APP_ID, 'backup_interval', $interval);
			$this->appConfig->setValueString(Application::APP_ID, 'backup_keep', (string)$keep);
			if (isset($b['userId'])) {
				$this->appConfig->setValueString(Application::APP_ID, 'backup_user', (string)$b['userId']);
			}
		}
		if (array_key_exists('defaultLocation', $data) && is_array($data['defaultLocation'])) {
			[$lat, $lon, $name] = $this->validateLocation($data['defaultLocation']);
			$this->appConfig->setValueString(Application::APP_ID, 'default_lat', $lat);
			$this->appConfig->setValueString(Application::APP_ID, 'default_lon', $lon);
			$this->appConfig->setValueString(Application::APP_ID, 'default_location_name', $name);
		}
	}

	/**
	 * @return array{mode:string,lastRun:int,ok:bool,message:string}
	 */
	public function getCronStatus(): array {
		try {
			$mode = $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax');
		} catch (\Throwable) {
			$mode = 'ajax';
		}
		try {
			$lastRun = $this->appConfig->getValueInt('core', 'lastcron', 0);
		} catch (\Throwable) {
			$lastRun = (int)$this->config->getAppValue('core', 'lastcron', '0');
		}
		$age = time() - $lastRun;
		$ok = $mode === 'cron' && $lastRun > 0 && $age < 1200;
		if ($mode !== 'cron') {
			$message = 'Die Hintergrundjobs laufen im Modus „' . $mode . '“. Für pünktlichen Versand bitte in den Grundeinstellungen „Cron“ wählen und einen System-Cronjob einrichten.';
		} elseif ($lastRun === 0) {
			$message = 'Der Cronjob ist eingerichtet, wurde aber noch nie ausgeführt.';
		} elseif (!$ok) {
			$message = 'Der letzte Cron-Lauf ist über 20 Minuten her. Bitte den System-Cronjob prüfen.';
		} else {
			$message = 'Hintergrundjobs laufen regelmäßig.';
		}
		return ['mode' => $mode, 'lastRun' => $lastRun, 'ok' => $ok, 'message' => $message];
	}

	// ---- Benutzer ------------------------------------------------------------

	public function getUserLocation(string $userId): ?Location {
		$own = Location::fromValues(
			$this->userValue($userId, Application::APP_ID, 'lat'),
			$this->userValue($userId, Application::APP_ID, 'lon'),
			$this->userValue($userId, Application::APP_ID, 'location_name'),
		);
		return $own ?? $this->getDefaultLocation();
	}

	public function getUserTimezone(string $userId): string {
		$candidates = [
			$this->userValue($userId, Application::APP_ID, 'timezone'),
			$this->userValue($userId, 'core', 'timezone'),
			$this->config->getSystemValueString('default_timezone', ''),
			'Europe/Berlin',
		];
		foreach ($candidates as $tz) {
			if ($tz !== '' && in_array($tz, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
				return $tz;
			}
		}
		return 'UTC';
	}

	public function getUserSettings(string $userId): array {
		$own = Location::fromValues(
			$this->userValue($userId, Application::APP_ID, 'lat'),
			$this->userValue($userId, Application::APP_ID, 'lon'),
			$this->userValue($userId, Application::APP_ID, 'location_name'),
		);
		$default = $this->getDefaultLocation();
		$effective = $own ?? $default;
		$defaultChannel = $this->userValue($userId, Application::APP_ID, 'default_channel');
		return [
			'location' => [
				'name' => $own?->name ?? '',
				'latitude' => $own?->latitude,
				'longitude' => $own?->longitude,
			],
			'usesDefaultLocation' => $own === null && $default !== null,
			'effectiveLocation' => $effective === null ? null : [
				'name' => $effective->name,
				'latitude' => $effective->latitude,
				'longitude' => $effective->longitude,
			],
			'timezone' => $this->getUserTimezone($userId),
			'defaultChannelId' => $defaultChannel !== '' ? (int)$defaultChannel : null,
			'cron' => $this->getCronStatus(),
		];
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function updateUserSettings(string $userId, array $data): void {
		if (array_key_exists('location', $data) && is_array($data['location'])) {
			[$lat, $lon, $name] = $this->validateLocation($data['location']);
			$this->setUserValue($userId, 'lat', $lat);
			$this->setUserValue($userId, 'lon', $lon);
			$this->setUserValue($userId, 'location_name', $name);
		}
		if (array_key_exists('timezone', $data)) {
			$tz = (string)$data['timezone'];
			if ($tz !== '' && !in_array($tz, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
				throw new \InvalidArgumentException('Unbekannte Zeitzone.');
			}
			$this->setUserValue($userId, 'timezone', $tz);
		}
		if (array_key_exists('defaultChannelId', $data)) {
			$id = $data['defaultChannelId'];
			$this->setUserValue($userId, 'default_channel', $id === null || $id === '' ? '' : (string)(int)$id);
		}
	}

	/**
	 * @return array{0:string,1:string,2:string}
	 */
	private function validateLocation(array $loc): array {
		$lat = $loc['latitude'] ?? '';
		$lon = $loc['longitude'] ?? '';
		$name = mb_substr(trim((string)($loc['name'] ?? '')), 0, 120);
		if (($lat === '' || $lat === null) && ($lon === '' || $lon === null)) {
			return ['', '', $name];
		}
		if (Location::fromValues($lat, $lon) === null) {
			throw new \InvalidArgumentException('Bitte gültige Koordinaten angeben (Breite −90 bis 90, Länge −180 bis 180).');
		}
		return [(string)round((float)$lat, 6), (string)round((float)$lon, 6), $name];
	}
}
