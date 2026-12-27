<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\ITempManager;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Aktualisiert die App direkt aus den Releases des GitHub-Repositorys.
 *
 * Ablauf: neuestes Release abfragen, Paket und Prüfsumme laden, SHA-256 vergleichen,
 * Paket prüfen (App-ID, Version, Nextcloud- und PHP-Version), App-Ordner austauschen,
 * Datenbank-Migrationen wie beim Update aus dem App Store ausführen. Schlägt etwas fehl,
 * wird der alte Ordner zurückgelegt.
 */
class SelfUpdateService {
	public const DEFAULT_REPO = 'ElkanaKorach/telegramplaner';
	public const DEFAULT_API = 'https://api.github.com';
	private const MAX_BYTES = 60 * 1024 * 1024;
	private const LOCK_SECONDS = 900;

	public function __construct(
		private IClientService $clients,
		private IConfig $config,
		private IAppManager $appManager,
		private ITempManager $temp,
		private IGroupManager $groups,
		private INotificationManager $notifications,
		private LoggerInterface $logger,
	) {
	}

	public function repo(): string {
		$repo = trim($this->config->getAppValue(Application::APP_ID, 'update_repo', self::DEFAULT_REPO));
		return preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repo) === 1 ? $repo : self::DEFAULT_REPO;
	}

	private function apiBase(): string {
		$base = rtrim(trim($this->config->getAppValue(Application::APP_ID, 'update_api', self::DEFAULT_API)), '/');
		return preg_match('#^https?://#', $base) === 1 ? $base : self::DEFAULT_API;
	}

	public function autoCheck(): bool {
		return $this->config->getAppValue(Application::APP_ID, 'update_autocheck', 'yes') === 'yes';
	}

	public function setAutoCheck(bool $enabled): void {
		$this->config->setAppValue(Application::APP_ID, 'update_autocheck', $enabled ? 'yes' : 'no');
	}

	public function installedVersion(): string {
		return $this->appManager->getAppVersion(Application::APP_ID, false);
	}

	/**
	 * Stand für die Verwaltung. Ohne $refresh wird GitHub nicht abgefragt.
	 */
	public function status(bool $refresh = false): array {
		$problems = [];
		$latest = null;
		$checkFailed = false;
		if ($refresh) {
			try {
				$latest = $this->check();
			} catch (\Throwable $e) {
				$problems[] = $e->getMessage();
				$checkFailed = true;
			}
		}
		$latest ??= $this->cachedLatest();
		$installed = $this->installedVersion();
		$paths = $this->paths();
		if ($paths['problem'] !== null) {
			$problems[] = $paths['problem'];
		}
		$leftover = $this->leftoverProblem();
		if ($leftover !== null) {
			$problems[] = $leftover;
		}
		$last = json_decode($this->config->getAppValue(Application::APP_ID, 'update_last', ''), true);
		return [
			'installed' => $installed,
			'repo' => $this->repo(),
			'repoUrl' => 'https://github.com/' . $this->repo(),
			'latest' => $latest,
			'available' => $latest !== null && version_compare($latest['version'], $installed, '>'),
			'checkedAt' => (int)$this->config->getAppValue(Application::APP_ID, 'update_checked_at', '0') ?: null,
			'autoCheck' => $this->autoCheck(),
			'appPath' => $paths['app'],
			'writable' => $paths['problem'] === null,
			'problems' => $problems,
			'checkFailed' => $checkFailed,
			'lastUpdate' => is_array($last) ? $last : null,
		];
	}

	private function cachedLatest(): ?array {
		$data = json_decode($this->config->getAppValue(Application::APP_ID, 'update_latest', ''), true);
		return is_array($data) && isset($data['version']) ? $data : null;
	}

	/**
	 * Neuestes Release bei GitHub abfragen und merken.
	 */
	public function check(): array {
		$url = $this->apiBase() . '/repos/' . $this->repo() . '/releases/latest';
		try {
			$response = $this->clients->newClient()->get($url, [
				'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'telegramplaner-updater'],
				'timeout' => 20,
			]);
		} catch (\Throwable $e) {
			$code = method_exists($e, 'getResponse') && $e->getResponse() !== null ? $e->getResponse()->getStatusCode() : 0;
			if ($code === 404) {
				throw new ValidationException('Im Repository ' . $this->repo() . ' gibt es noch kein veröffentlichtes Release.');
			}
			if ($code === 403 || $code === 429) {
				throw new ValidationException('GitHub hat zu viele Anfragen von diesem Server gezählt. Bitte in einer Stunde erneut versuchen.');
			}
			throw new ValidationException('GitHub ist nicht erreichbar: ' . $e->getMessage());
		}
		$data = json_decode((string)$response->getBody(), true);
		if (!is_array($data) || !isset($data['tag_name'])) {
			throw new ValidationException('Die Antwort von GitHub war unvollständig.');
		}
		$version = ltrim((string)$data['tag_name'], 'vV');
		if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
			throw new ValidationException('Das neueste Release hat keine gültige Versionsnummer: ' . $data['tag_name']);
		}
		$package = 'telegramplaner-' . $version . '.tar.gz';
		$asset = null;
		$checksum = null;
		foreach ((array)($data['assets'] ?? []) as $a) {
			if (($a['name'] ?? '') === $package) {
				$asset = $a;
			} elseif (($a['name'] ?? '') === $package . '.sha256') {
				$checksum = $a;
			}
		}
		$latest = [
			'version' => $version,
			'tag' => (string)$data['tag_name'],
			'name' => (string)($data['name'] ?? $data['tag_name']),
			'notes' => mb_substr((string)($data['body'] ?? ''), 0, 20000),
			'url' => (string)($data['html_url'] ?? ''),
			'publishedAt' => isset($data['published_at']) ? (strtotime((string)$data['published_at']) ?: null) : null,
			'package' => $asset ? ['name' => $package, 'url' => (string)$asset['browser_download_url'], 'size' => (int)($asset['size'] ?? 0)] : null,
			'checksumUrl' => $checksum ? (string)$checksum['browser_download_url'] : null,
		];
		$this->config->setAppValue(Application::APP_ID, 'update_latest', json_encode($latest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		$this->config->setAppValue(Application::APP_ID, 'update_checked_at', (string)time());
		return $latest;
	}

	/**
	 * Einmal täglich: nach Updates suchen und die Administratoren einmal je Version benachrichtigen.
	 */
	public function checkAndNotify(): ?string {
		if (!$this->autoCheck()) {
			return null;
		}
		try {
			$latest = $this->check();
		} catch (ValidationException $e) {
			// Kein Release, GitHub nicht erreichbar oder Grenze erreicht: morgen wieder, ohne Fehlermeldung im Protokoll
			$this->logger->debug('Telegram-Planer: Update-Prüfung übersprungen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			return null;
		}
		$installed = $this->installedVersion();
		if (!version_compare($latest['version'], $installed, '>')) {
			return null;
		}
		// Erst melden, wenn das Paket am Release hängt (der Release-Workflow braucht ein paar Minuten)
		if ($latest['package'] === null || $latest['checksumUrl'] === null) {
			return null;
		}
		if ($this->config->getAppValue(Application::APP_ID, 'update_notified', '') === $latest['version']) {
			return null;
		}
		$this->config->setAppValue(Application::APP_ID, 'update_notified', $latest['version']);
		$admin = $this->groups->get('admin');
		foreach ($admin ? $admin->getUsers() : [] as $user) {
			try {
				$n = $this->notifications->createNotification();
				$n->setApp(Application::APP_ID)
					->setUser($user->getUID())
					->setDateTime(new \DateTime())
					->setObject('update', $latest['version'])
					->setSubject('update_available', ['version' => $latest['version'], 'installed' => $installed]);
				$this->notifications->notify($n);
			} catch (\Throwable $e) {
				$this->logger->warning('Telegram-Planer: Update-Hinweis fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
			}
		}
		return $latest['version'];
	}

	/**
	 * App-Ordner und ob der Webserver ihn austauschen darf. Nötig sind nur Schreibrechte im Ordner darüber
	 * (apps bzw. custom_apps): Der alte App-Ordner wird dort nur umbenannt, der neue gehört dem Webserver.
	 * So klappt das Update auch, wenn die App von Hand (z. B. per FileZilla als root) hochgeladen wurde.
	 *
	 * @return array{app: string, parent: string, problem: ?string}
	 */
	private function paths(): array {
		$app = rtrim($this->appManager->getAppPath(Application::APP_ID), '/');
		$parent = dirname($app);
		$problem = null;
		$user = self::webUser();
		if (!is_writable($parent)) {
			$problem = 'Der Webserver darf im Ordner ' . $parent . ' nichts anlegen. Einmal als root ausführen: '
				. 'chown ' . $user . ':' . $user . ' ' . $parent;
		} elseif ($this->foreignDirs($app) !== []) {
			// Gehören Teile der App root (z. B. per FileZilla hochgeladen), bliebe nach dem Update eine Kopie liegen,
			// die der Webserver nicht löschen kann – und die blockiert den Nextcloud-Updater.
			$problem = 'Teile des App-Ordners gehören nicht dem Webserver (z. B. per FileZilla als root hochgeladen). '
				. 'Einmal als root ausführen: chown -R ' . $user . ':' . $user . ' ' . $app;
		}
		return ['app' => $app, 'parent' => $parent, 'problem' => $problem];
	}

	/** Benutzer, unter dem PHP läuft (meist www-data). */
	public static function webUser(): string {
		if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
			$info = posix_getpwuid(posix_geteuid());
			if (is_array($info) && ($info['name'] ?? '') !== '') {
				return (string)$info['name'];
			}
		}
		return 'www-data';
	}

	/**
	 * Ordner im Baum, in denen der Webserver nicht schreiben darf (höchstens $limit).
	 *
	 * @return string[]
	 */
	private function foreignDirs(string $root, int $limit = 5): array {
		$out = [];
		$walk = function (string $dir) use (&$walk, &$out, $limit): void {
			if (count($out) >= $limit || is_link($dir)) {
				return;
			}
			if (!is_writable($dir)) {
				$out[] = $dir;
				return;
			}
			foreach (scandir($dir) ?: [] as $item) {
				if ($item !== '.' && $item !== '..' && is_dir($dir . '/' . $item)) {
					$walk($dir . '/' . $item);
				}
			}
		};
		if (is_dir($root)) {
			$walk($root);
		}
		return $out;
	}

	/**
	 * Zurückgelassene Kopien früherer Updates (.telegramplaner-alt-…, .telegramplaner-update-…) entfernen.
	 * Was der Webserver nicht löschen darf, wird zurückgegeben: Es blockiert den Nextcloud-Updater.
	 *
	 * @return string[]
	 */
	public function leftovers(): array {
		$app = rtrim($this->appManager->getAppPath(Application::APP_ID), '/');
		$parent = dirname($app);
		$left = [];
		foreach (array_merge(
			glob($parent . '/.' . Application::APP_ID . '-alt-*', GLOB_ONLYDIR) ?: [],
			glob($parent . '/.' . Application::APP_ID . '-update-*', GLOB_ONLYDIR) ?: [],
		) as $dir) {
			// laufendes Update nicht stören
			if (str_contains($dir, '-update-') && @filemtime($dir) > time() - 1800) {
				continue;
			}
			$this->removeTree($dir);
			if (file_exists($dir)) {
				$left[] = $dir;
			}
		}
		return $left;
	}

	/** Hinweis mit dem Befehl zum Löschen, oder null. */
	public function leftoverProblem(): ?string {
		$left = $this->leftovers();
		if ($left === []) {
			return null;
		}
		return 'Eine alte Kopie des Telegram-Planers gehört root und blockiert das Nextcloud-Update („Check for write permissions“). '
			. 'Einmal als root löschen: rm -rf ' . implode(' ', array_map('escapeshellarg', $left));
	}

	/**
	 * Auf das neueste Release aktualisieren.
	 *
	 * @return array{from: string, to: string}
	 */
	public function update(?string $userId = null): array {
		if (function_exists('set_time_limit')) {
			@set_time_limit(600);
		}
		$this->lock();
		$download = null;
		$work = null;
		try {
			$from = $this->installedVersion();
			$latest = $this->check();
			$to = $latest['version'];
			if (!version_compare($to, $from, '>')) {
				throw new ValidationException('Der Telegram-Planer ist bereits auf dem neuesten Stand (' . $from . ').');
			}
			if ($latest['package'] === null || $latest['checksumUrl'] === null) {
				throw new ValidationException('Das Release ' . $latest['tag'] . ' enthält kein vollständiges Paket mit Prüfsumme. Bitte später erneut versuchen.');
			}
			$paths = $this->paths();
			if ($paths['problem'] !== null) {
				throw new ValidationException($paths['problem']);
			}

			$expected = $this->expectedHash($latest['checksumUrl'], $latest['package']['name']);
			$download = $this->download($latest['package']['url']);
			$actual = hash_file('sha256', $download);
			if (!hash_equals($expected, (string)$actual)) {
				throw new ValidationException('Die Prüfsumme des heruntergeladenen Pakets stimmt nicht. Das Update wurde nicht installiert.');
			}

			$work = $paths['parent'] . '/.' . Application::APP_ID . '-update-' . bin2hex(random_bytes(4));
			if (!@mkdir($work, 0750)) {
				throw new ValidationException('Der Arbeitsordner für das Update konnte nicht angelegt werden: ' . $work);
			}
			$this->extract($download, $work . '/new');
			$newApp = $work . '/new/' . Application::APP_ID;
			$this->validatePackage($newApp, $to);

			// Ordner tauschen. Der alte Ordner wird nur im selben Verzeichnis umbenannt (versteckt, Nextcloud
			// übersieht Ordner mit Punkt) – dafür reichen Schreibrechte in apps, auch wenn er root gehört.
			$this->purgeBackups($paths['parent']);
			$old = $paths['parent'] . '/.' . Application::APP_ID . '-alt-' . preg_replace('/[^0-9.]/', '', $from) . '-' . bin2hex(random_bytes(3));
			if (!@rename($paths['app'], $old)) {
				throw new ValidationException('Der bisherige App-Ordner konnte nicht beiseitegelegt werden. Darf der Webserver im Ordner ' . $paths['parent'] . ' schreiben?');
			}
			if (!@rename($newApp, $paths['app'])) {
				@rename($old, $paths['app']);
				throw new ValidationException('Der neue App-Ordner konnte nicht eingesetzt werden. Die bisherige Version ist unverändert.');
			}
			$this->resetOpcache();

			try {
				$this->upgrade();
			} catch (\Throwable $e) {
				$this->logger->error('Telegram-Planer: Update auf ' . $to . ' fehlgeschlagen, alte Version wird zurückgelegt: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
				@rename($paths['app'], $work . '/failed');
				@rename($old, $paths['app']);
				$this->resetOpcache();
				$this->appManager->clearAppsCache();
				throw new ValidationException('Die Datenbank-Anpassung für ' . $to . ' ist fehlgeschlagen; die Version ' . $from . ' ist wieder aktiv. Fehler: ' . $e->getMessage());
			}

			// Alte Fassung entfernen; gehört sie nicht dem Webserver, bleibt sie versteckt liegen
			$this->removeTree($old);
			if (file_exists($old)) {
				$this->logger->info('Telegram-Planer: Die alte Fassung bleibt in ' . $old . ' liegen (gehört nicht dem Webserver) und kann gelöscht werden.', ['app' => Application::APP_ID]);
			}
			$this->config->setAppValue(Application::APP_ID, 'update_last', json_encode([
				'from' => $from, 'to' => $to, 'at' => time(), 'by' => $userId,
			]));
			$this->config->deleteAppValue(Application::APP_ID, 'update_notified');
			$this->logger->info('Telegram-Planer: von ' . $from . ' auf ' . $to . ' aktualisiert' . ($userId ? ' (' . $userId . ')' : ''), ['app' => Application::APP_ID]);
			return ['from' => $from, 'to' => $to];
		} finally {
			if ($work !== null) {
				$this->removeTree($work);
			}
			if ($download !== null) {
				@unlink($download);
			}
			$this->unlock();
		}
	}

	private function lock(): void {
		$since = (int)$this->config->getAppValue(Application::APP_ID, 'update_running', '0');
		if ($since > 0 && time() - $since < self::LOCK_SECONDS) {
			throw new ValidationException('Ein Update läuft bereits. Bitte einen Moment warten.');
		}
		$this->config->setAppValue(Application::APP_ID, 'update_running', (string)time());
	}

	private function unlock(): void {
		$this->config->deleteAppValue(Application::APP_ID, 'update_running');
	}

	private function expectedHash(string $url, string $package): string {
		$body = (string)$this->clients->newClient()->get($url, [
			'headers' => ['User-Agent' => 'telegramplaner-updater'],
			'timeout' => 30,
		])->getBody();
		foreach (preg_split('/\R/', trim($body)) as $line) {
			if (preg_match('/^([a-f0-9]{64})\s+\*?(\S+)$/i', trim($line), $m) === 1 && ($m[2] === $package || basename($m[2]) === $package)) {
				return strtolower($m[1]);
			}
		}
		if (preg_match('/^[a-f0-9]{64}$/i', trim($body)) === 1) {
			return strtolower(trim($body));
		}
		throw new ValidationException('Die Prüfsummen-Datei des Releases ist unlesbar.');
	}

	private function download(string $url): string {
		$file = $this->temp->getTemporaryFile('.tar.gz');
		if ($file === false) {
			throw new ValidationException('Keine temporäre Datei für den Download möglich.');
		}
		try {
			$this->clients->newClient()->get($url, [
				'headers' => ['User-Agent' => 'telegramplaner-updater', 'Accept' => 'application/octet-stream'],
				'timeout' => 180,
				'sink' => $file,
			]);
		} catch (\Throwable $e) {
			@unlink($file);
			throw new ValidationException('Das Paket konnte nicht heruntergeladen werden: ' . $e->getMessage());
		}
		$size = (int)@filesize($file);
		if ($size <= 0 || $size > self::MAX_BYTES) {
			@unlink($file);
			throw new ValidationException('Das heruntergeladene Paket hat eine unerwartete Größe (' . $size . ' Bytes).');
		}
		return $file;
	}

	/**
	 * Paket entpacken. Jeder Eintrag muss im Ordner „telegramplaner/“ liegen; Verweise nach außen werden abgelehnt.
	 */
	private function extract(string $archive, string $target): void {
		if (!class_exists(\PharData::class)) {
			throw new ValidationException('PHP kann keine tar.gz-Pakete lesen (Erweiterung „phar“ fehlt).');
		}
		try {
			$phar = new \PharData($archive);
			$prefix = 'phar://' . $archive . '/';
			$count = 0;
			foreach (new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::SELF_FIRST) as $entry) {
				$path = str_replace('\\', '/', substr($entry->getPathname(), strlen($prefix)));
				$count++;
				if ($path === '' || str_starts_with($path, '/') || preg_match('#(^|/)\.\.(/|$)#', $path) === 1
					|| !str_starts_with($path . '/', Application::APP_ID . '/')) {
					throw new ValidationException('Das Paket enthält einen unzulässigen Eintrag: ' . $path);
				}
				if ($entry->isLink()) {
					throw new ValidationException('Das Paket enthält einen Verweis (' . $path . ').');
				}
			}
			if ($count === 0 || $count > 20000) {
				throw new ValidationException('Das Paket ist leer oder ungewöhnlich groß.');
			}
			if (!@mkdir($target, 0750, true)) {
				throw new ValidationException('Entpacken nicht möglich: Ordner ' . $target);
			}
			$phar->extractTo($target, null, true);
		} catch (ValidationException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new ValidationException('Das Paket ist beschädigt: ' . $e->getMessage());
		}
	}

	/**
	 * Neues Paket prüfen, bevor es eingesetzt wird.
	 */
	private function validatePackage(string $dir, string $version): void {
		$info = $dir . '/appinfo/info.xml';
		if (!is_file($info)) {
			throw new ValidationException('Im Paket fehlt appinfo/info.xml.');
		}
		$prev = libxml_use_internal_errors(true);
		$xml = simplexml_load_string((string)file_get_contents($info), \SimpleXMLElement::class, LIBXML_NONET);
		libxml_use_internal_errors($prev);
		if ($xml === false || (string)$xml->id !== Application::APP_ID) {
			throw new ValidationException('Das Paket ist kein Telegram-Planer.');
		}
		if ((string)$xml->version !== $version) {
			throw new ValidationException('Die Version im Paket (' . (string)$xml->version . ') passt nicht zum Release (' . $version . ').');
		}
		$nc = (int)\OCP\Util::getVersion()[0];
		$deps = $xml->dependencies->nextcloud ?? null;
		if ($deps !== null) {
			$min = (int)($deps['min-version'] ?? 0);
			$max = (int)($deps['max-version'] ?? 999);
			if ($nc < $min || $nc > $max) {
				throw new ValidationException('Version ' . $version . ' läuft mit Nextcloud ' . $min . ' bis ' . $max . ', hier ist Nextcloud ' . $nc . ' installiert.');
			}
		}
		$php = (string)($xml->dependencies->php['min-version'] ?? '');
		if ($php !== '' && version_compare(PHP_VERSION, $php, '<')) {
			throw new ValidationException('Version ' . $version . ' braucht PHP ' . $php . ', hier läuft PHP ' . PHP_VERSION . '.');
		}
		foreach (['lib/AppInfo/Application.php', 'js'] as $required) {
			if (!file_exists($dir . '/' . $required)) {
				throw new ValidationException('Das Paket ist unvollständig (' . $required . ' fehlt).');
			}
		}
	}

	/**
	 * Migrationen und Wartungsschritte wie beim Update aus dem App Store.
	 */
	private function upgrade(): void {
		$this->appManager->clearAppsCache();
		if (method_exists($this->appManager, 'upgradeApp')) {
			$this->appManager->upgradeApp(Application::APP_ID);
			return;
		}
		if (!\OC_App::updateApp(Application::APP_ID)) {
			throw new \RuntimeException('Nextcloud hat das Update der App abgelehnt.');
		}
	}

	private function resetOpcache(): void {
		if (function_exists('opcache_reset')) {
			@opcache_reset();
		}
		clearstatcache(true);
	}

	/**
	 * Zurückgelassene alte Fassungen früherer Updates löschen, soweit der Webserver das darf.
	 */
	private function purgeBackups(string $parent): void {
		foreach (glob($parent . '/.' . Application::APP_ID . '-alt-*', GLOB_ONLYDIR) ?: [] as $dir) {
			$this->removeTree($dir);
		}
	}

	private function removeTree(string $path): void {
		if (is_link($path) || is_file($path)) {
			@unlink($path);
			return;
		}
		if (!is_dir($path)) {
			return;
		}
		foreach (scandir($path) ?: [] as $item) {
			if ($item !== '.' && $item !== '..') {
				$this->removeTree($path . '/' . $item);
			}
		}
		@rmdir($path);
	}
}
