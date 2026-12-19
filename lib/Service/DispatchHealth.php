<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\BackgroundJob\DispatchJob;
use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/**
 * Wacht über den Versand.
 *
 * Bricht ein Versandlauf hart ab (z. B. weil PHP der Arbeitsspeicher ausgeht), blieben sonst zwei Dinge hängen:
 * Nextcloud hält den Versand-Job für „läuft noch“ und startet ihn erst nach 12 Stunden wieder, und die Sperre
 * gegen doppelten Versand bleibt eine Stunde bestehen. In dieser Zeit ginge kein einziger Post raus – ohne
 * Eintrag im Verlauf. Diese Klasse räumt nach so einem Abbruch sofort auf, vermerkt ihn am betroffenen Post
 * und erkennt hängende Läufe auch nachträglich (siehe WatchdogJob).
 */
class DispatchHealth {
	/** Ein Versandlauf dauert höchstens etwa 5 Minuten; länger „reserviert“ heißt: abgebrochen */
	public const STUCK_AFTER = 15 * 60;
	public const LOCK_KEY = 'telegramplaner/dispatch';

	private bool $armed = false;
	private bool $registered = false;
	private bool $locked = false;
	private ?IJob $job = null;
	private ?Post $current = null;
	private ?int $expected = null;
	private ?string $reserve = null;

	public function __construct(
		private IJobList $jobList,
		private IConfig $config,
		private PostMapper $posts,
		private LogEntryMapper $log,
		private NotificationService $notifications,
		private SettingsService $settings,
		private ILockingProvider $locking,
		private IDBConnection $db,
		private LoggerInterface $logger,
	) {
	}

	// ---------- Schutz während eines Laufs ----------

	/**
	 * Aufruf direkt nach dem Belegen der Versandsperre.
	 */
	public function arm(?IJob $job): void {
		$this->job = $job;
		$this->armed = true;
		$this->locked = true;
		$this->current = null;
		// Etwas Arbeitsspeicher zurückhalten, damit nach „Allowed memory size exhausted“ noch aufgeräumt werden kann
		$this->reserve = str_repeat("\0", 2 * 1024 * 1024);
		if (!$this->registered) {
			register_shutdown_function([$this, 'onShutdown']);
			$this->registered = true;
		}
		$this->safely(fn () => $this->config->setAppValue(Application::APP_ID, 'dispatch_started', (string)time()));
	}

	public function current(?Post $post): void {
		$this->current = $post;
		$this->expected = $post?->getNextRun();
	}

	public function disarm(): void {
		$this->armed = false;
		$this->current = null;
		$this->expected = null;
		$this->job = null;
		$this->reserve = null;
	}

	/**
	 * Aufruf direkt nach dem Freigeben der Versandsperre.
	 */
	public function lockReleased(): void {
		$this->locked = false;
		$this->safely(fn () => $this->config->deleteAppValue(Application::APP_ID, 'dispatch_started'));
	}

	/**
	 * Gibt die Versandsperre frei, wenn sie seit über 15 Minuten belegt ist – dann ist der Lauf, der sie hält,
	 * abgestürzt. Ein laufender Versand braucht höchstens etwa 5 Minuten.
	 */
	public function releaseStaleLock(): bool {
		$since = $this->lockSince();
		if ($since === null || $since > time() - self::STUCK_AFTER) {
			return false;
		}
		try {
			$this->locking->releaseLock(self::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (\Throwable) {
			return false;
		}
		$this->safely(fn () => $this->config->deleteAppValue(Application::APP_ID, 'dispatch_started'));
		return true;
	}

	private function lockSince(): ?int {
		$v = (int)$this->config->getAppValue(Application::APP_ID, 'dispatch_started', '0');
		return $v > 0 ? $v : null;
	}

	private function safely(callable $fn): void {
		try {
			$fn();
		} catch (\Throwable) {
		}
	}

	/**
	 * Läuft nur, wenn PHP mitten im Versand beendet wurde.
	 */
	public function onShutdown(): void {
		if (!$this->armed) {
			return;
		}
		$this->reserve = null;
		$this->armed = false;
		$error = error_get_last();
		$fatal = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
		$raw = $error !== null && ($error['type'] & $fatal) !== 0
			? (string)$error['message']
			: 'Der Versand wurde unerwartet beendet.';
		$message = $this->explain($raw);

		if ($this->locked) {
			$this->safely(fn () => $this->locking->releaseLock(self::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE));
			$this->safely(fn () => $this->config->deleteAppValue(Application::APP_ID, 'dispatch_started'));
			$this->locked = false;
		}
		if ($this->job !== null) {
			try {
				$this->jobList->unlockJob($this->job);
			} catch (\Throwable) {
			}
		}
		$post = $this->current;
		try {
			$this->config->setAppValue(Application::APP_ID, 'dispatch_crash', json_encode([
				'at' => time(),
				'postId' => $post?->getId(),
				'title' => $post?->getTitle(),
				'message' => mb_substr($message, 0, 1000),
			], JSON_UNESCAPED_UNICODE));
		} catch (\Throwable) {
		}
		try {
			$this->logger->error('Telegram-Planer: Versand abgebrochen' . ($post !== null ? ' bei Post ' . $post->getId() : '') . ': ' . $raw, ['app' => Application::APP_ID]);
		} catch (\Throwable) {
		}
		if ($post !== null) {
			try {
				$fresh = $this->posts->findById((int)$post->getId());
				$occurrence = (int)($this->expected ?? time());
				if ($this->expected !== null && $fresh->getNextRun() !== null && (int)$fresh->getNextRun() === $this->expected) {
					// Der Termin war noch nicht beansprucht: Post anhalten, sonst bricht jeder weitere Lauf hier wieder ab
					$fresh->setNextRun(null);
					$message .= ' Der Post wurde angehalten, damit die übrigen Posts weiter gesendet werden. Bitte prüfen und neu speichern.';
				}
				$fresh->setLastStatus(LogEntry::STATUS_ERROR);
				$fresh->setLastError(mb_substr($message, 0, 2000));
				$fresh->setRetryCount(0);
				$fresh->setRetryOccurrence(null);
				$this->posts->update($fresh);
				$entry = new LogEntry();
				$entry->setUserId($fresh->getUserId());
				$entry->setPostId($fresh->getId());
				$entry->setChannelId($fresh->getChannelId());
				$entry->setPostTitle($fresh->getTitle());
				$entry->setOccurrence($occurrence);
				$entry->setSentAt(time());
				$entry->setStatus(LogEntry::STATUS_ERROR);
				$entry->setError(mb_substr($message, 0, 2000));
				$entry->setManual(false);
				$this->log->insert($entry);
				$this->notifications->notify([$fresh->getUserId()], 'send_failed', ['error' => mb_substr($message, 0, 500)], $fresh);
			} catch (\Throwable) {
			}
		}
		$this->current = null;
		$this->job = null;
	}

	private function explain(string $raw): string {
		if (str_contains($raw, 'Allowed memory size')) {
			return 'Der Versand wurde abgebrochen, weil PHP der Arbeitsspeicher ausging (memory_limit ' . ini_get('memory_limit')
				. '). Meist liegt das an einem sehr großen Bild. Bitte das Bild verkleinern oder memory_limit erhöhen.';
		}
		if (str_contains($raw, 'Maximum execution time')) {
			return 'Der Versand wurde abgebrochen, weil er zu lange dauerte (max_execution_time ' . ini_get('max_execution_time') . ' s).';
		}
		return 'Der Versand wurde unerwartet abgebrochen: ' . mb_substr($raw, 0, 600);
	}

	// ---------- Zustand und Reparatur ----------

	/**
	 * Zustand des Versands für Verwaltung und occ telegramplaner:diagnose.
	 */
	public function status(): array {
		$now = time();
		$job = $this->jobDetails();
		$reservedAt = (int)($job['reserved_at'] ?? 0);
		$lastRun = (int)($job['last_run'] ?? 0);
		$stuck = $reservedAt > 0 && $reservedAt < $now - self::STUCK_AFTER;
		$lockSince = $this->lockSince();
		$lockStuck = $lockSince !== null && $lockSince < $now - self::STUCK_AFTER;
		$cron = $this->settings->getCronStatus();
		$overdue = $this->posts->countOverdue($now - 15 * 60);
		$crash = json_decode($this->config->getAppValue(Application::APP_ID, 'dispatch_crash', ''), true);
		if (!is_array($crash) || (int)($crash['at'] ?? 0) < $now - 7 * 86400) {
			$crash = null;
		}

		$problems = [];
		$idle = null;
		if (!$cron['ok']) {
			$problems[] = $cron['message'];
		} elseif ($cron['mode'] === 'cron' && ($idle = $this->cronIdleSince($now)) !== null) {
			$problems[] = sprintf(
				'Cron läuft, führt aber keine Hintergrundjobs aus – der letzte Job irgendeiner App lief %s. '
				. 'Häufigste Ursache seit Nextcloud 30: Im Cron-Eintrag steht etwas hinter „cron.php“, '
				. 'etwa „cron.php /dev/null“ ohne „>“. Nextcloud hält das für den Namen eines Jobs und führt nur diesen aus. '
				. 'Richtig: „php -f /var/www/nextcloud/cron.php > /dev/null 2>&1“ (z. B. in /etc/cron.d/nextcloud oder „crontab -u www-data -e“).',
				$idle === 0 ? 'noch nie' : $this->ago($idle)
			);
		}
		if ($job === null) {
			$problems[] = 'Der Versand-Job fehlt in Nextcloud. „Reparieren“ legt ihn neu an.';
		} elseif ($stuck) {
			$problems[] = sprintf('Der Versand-Job gilt seit %s als „läuft noch“ – ein Lauf wurde abgebrochen. Nextcloud würde ihn erst nach 12 Stunden wieder starten. „Reparieren“ gibt ihn sofort frei.', $this->ago($reservedAt));
		} elseif ($cron['ok'] && $idle === null && $lastRun > 0 && $lastRun < $now - 15 * 60) {
			$problems[] = sprintf('Der Versand-Job lief zuletzt %s, obwohl Cron läuft. Vermutlich halten andere Hintergrundjobs ihn auf.', $this->ago($lastRun));
		}
		if ($lockStuck) {
			$problems[] = sprintf('Die Versandsperre ist seit %s belegt – ein Lauf wurde abgebrochen. „Reparieren“ gibt sie frei.', $this->ago((int)$lockSince));
		}
		if ($overdue > 0) {
			$problems[] = sprintf('%d %s seit über 15 Minuten fällig und noch nicht gesendet.', $overdue, $overdue === 1 ? 'Post ist' : 'Posts sind');
		}
		$notices = [];
		if ($crash !== null) {
			$notices[] = 'Letzter Abbruch ' . $this->ago((int)$crash['at'])
				. (!empty($crash['postId']) ? ' bei „' . ($crash['title'] ?? '') . '“ (#' . $crash['postId'] . ')' : '')
				. ': ' . $crash['message'];
		}

		return [
			'ok' => $problems === [],
			'problems' => $problems,
			'notices' => $notices,
			'cron' => $cron,
			'job' => $job === null ? null : [
				'lastRun' => $lastRun ?: null,
				'reservedAt' => $reservedAt ?: null,
				'stuck' => $stuck,
			],
			'lockSince' => $lockSince,
			'overdue' => $overdue,
			'crash' => $crash,
			'memoryLimit' => (string)ini_get('memory_limit'),
			'repairable' => $job === null || $stuck || $lockStuck,
			'checkedAt' => $now,
		];
	}

	/**
	 * Läuft Cron, ohne Jobs auszuführen? Liefert den Zeitpunkt des letzten Jobs (0 = nie) oder null, wenn alles läuft.
	 * Nextcloud selbst merkt das nicht: Es meldet nur, wann cron.php zuletzt gestartet wurde.
	 */
	private function cronIdleSince(int $now): ?int {
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->max('last_run'))->from('jobs');
			$result = $qb->executeQuery();
			$last = (int)$result->fetchOne();
			$result->closeCursor();
			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->count('*'))
				->from('jobs')
				->where($qb->expr()->lte('last_checked', $qb->createNamedParameter($now - 3600, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('reserved_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
			$result = $qb->executeQuery();
			$waiting = (int)$result->fetchOne();
			$result->closeCursor();
		} catch (\Throwable) {
			return null;
		}
		// Viele Jobs seit über einer Stunde nicht mehr angefasst und keiner lief in der letzten Stunde
		return ($last < $now - 3600 && $waiting > 0) ? $last : null;
	}

	/**
	 * Hängenden Versand-Job und hängende Versandsperre freigeben bzw. fehlenden Job neu anlegen.
	 *
	 * @return string[] was getan wurde
	 */
	public function repair(): array {
		$done = [];
		$job = $this->findJob();
		if ($job === null) {
			$this->jobList->add(DispatchJob::class);
			$done[] = 'Versand-Job neu angelegt.';
			$this->logger->warning('Telegram-Planer: fehlender Versand-Job neu angelegt.', ['app' => Application::APP_ID]);
		} else {
			$details = $this->jobList->getDetailsById($job->getId());
			$reservedAt = (int)($details['reserved_at'] ?? 0);
			if ($reservedAt > 0 && $reservedAt < time() - self::STUCK_AFTER) {
				$this->jobList->unlockJob($job);
				$done[] = 'Hängenden Versand-Job freigegeben.';
				$this->logger->warning('Telegram-Planer: hängender Versand-Job freigegeben (reserviert seit ' . date('c', $reservedAt) . ').', ['app' => Application::APP_ID]);
			}
		}
		if ($this->releaseStaleLock()) {
			$done[] = 'Hängende Versandsperre freigegeben.';
			$this->logger->warning('Telegram-Planer: hängende Versandsperre freigegeben.', ['app' => Application::APP_ID]);
		}
		return $done;
	}

	/**
	 * Abbruch-Hinweis entfernen, wenn alles wieder läuft.
	 */
	public function clearCrash(): void {
		$this->config->deleteAppValue(Application::APP_ID, 'dispatch_crash');
	}

	private function findJob(): ?IJob {
		foreach ($this->jobList->getJobsIterator(DispatchJob::class, 1, 0) as $job) {
			return $job;
		}
		return null;
	}

	private function jobDetails(): ?array {
		$job = $this->findJob();
		if ($job === null) {
			return null;
		}
		return $this->jobList->getDetailsById($job->getId()) ?? [];
	}

	private function ago(int $ts): string {
		$minutes = intdiv(max(0, time() - $ts), 60);
		if ($minutes < 2) {
			return 'gerade eben';
		}
		if ($minutes < 120) {
			return 'vor ' . $minutes . ' Minuten';
		}
		$hours = intdiv($minutes, 60);
		return $hours < 48 ? 'vor ' . $hours . ' Stunden' : 'am ' . date('d.m.Y H:i', $ts);
	}
}
