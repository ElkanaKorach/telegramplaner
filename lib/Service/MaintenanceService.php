<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\PostMapper;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Regelmäßige Aufgaben neben dem Versand.
 */
class MaintenanceService {
	public function __construct(
		private UpdateService $updates,
		private ActionService $actions,
		private BackupService $backup,
		private HealthService $health,
		private VersionService $versions,
		private CommentService $comments,
		private CheckService $checks,
		private NotificationService $notifications,
		private PostMapper $posts,
		private SelfUpdateService $selfUpdate,
		private AgentKeyService $agentKeys,
		private StatsService $stats,
		private SightingService $sightings,
		private ReportService $reports,
		private LivestreamService $streams,
		private EventService $events,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/** Jede Minute: Nachrichten an die Bots lesen, geplante Aktionen ausführen. */
	public function minute(): array {
		$stats = ['updates' => 0, 'actions' => 0];
		try {
			$stats['updates'] = $this->updates->poll()['updates'];
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Lesen der Bot-Nachrichten fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
		try {
			$stats['actions'] = $this->actions->runDue(time());
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Geplante Aktionen fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
		try {
			$stats['events'] = $this->events->tickRecurring(time());
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Wiederkehrende Veranstaltungen fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
		try {
			$stats['streams'] = $this->streams->tick(time());
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Livestreams fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
		try {
			$stats['sightings'] = $this->sightings->tick(time());
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Neumond-Sichtung fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID]);
		}
		return $stats;
	}

	/** Stündlich: Sicherung (wenn fällig), Prüfung bald anstehender Posts, einmal täglich Kanal-Prüfung, Papierkorb und Update-Suche. */
	public function hourly(bool $forceDaily = false): array {
		$stats = ['backup' => null, 'checked' => 0, 'daily' => false];
		$this->safe(function () use (&$stats) {
			$stats['backup'] = $this->backup->backup();
		});
		$this->safe(function () use (&$stats) {
			$stats['checked'] = $this->precheck();
		});
		$this->safe(fn () => $this->comments->cleanupEditing());
		$this->safe(fn () => $this->stats->recordMembers());
		$this->safe(fn () => $this->reports->runDue(time()));
		$last = (int)$this->config->getAppValue(Application::APP_ID, 'daily_last_run', '0');
		if ($forceDaily || time() - $last >= 86400 - 600) {
			$this->config->setAppValue(Application::APP_ID, 'daily_last_run', (string)time());
			$stats['daily'] = true;
			$this->safe(fn () => $this->health->checkAll());
			$this->safe(fn () => $this->versions->purge());
			$this->safe(fn () => $this->selfUpdate->checkAndNotify());
			$this->safe(fn () => $this->agentKeys->purge());
		}
		return $stats;
	}

	/**
	 * Posts der nächsten 26 Stunden prüfen und die Autorin/den Autor bei Fehlern benachrichtigen (einmal je Termin).
	 */
	public function precheck(): int {
		$now = time();
		$count = 0;
		foreach ($this->posts->findAll() as $post) {
			$next = $post->getNextRun();
			if (!$post->getEnabled() || $next === null || $next < $now || $next > $now + 26 * 3600) {
				continue;
			}
			$key = 'precheck_' . $post->getId();
			if ((int)$this->config->getAppValue(Application::APP_ID, $key, '0') === $next) {
				continue;
			}
			$this->config->setAppValue(Application::APP_ID, $key, (string)$next);
			$count++;
			$result = $this->checks->check($post, $next, true);
			$errors = array_values(array_filter($result['issues'], static fn ($i) => $i['level'] === 'error'));
			if ($errors !== []) {
				$this->notifications->notify([$post->getUserId(), (string)$post->getUpdatedBy()], 'precheck', [
					'problems' => mb_substr(implode(' ', array_map(static fn ($i) => $i['message'], array_slice($errors, 0, 3))), 0, 500),
				], $post);
			}
		}
		return $count;
	}

	private function safe(callable $fn): void {
		try {
			$fn();
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: Wartung fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}
}
