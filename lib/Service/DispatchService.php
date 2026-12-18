<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Telegram\TelegramException;
use OCP\BackgroundJob\IJob;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Versendet fällige Posts. Wird vom Hintergrundjob und vom occ-Befehl aufgerufen.
 *
 * Grundsatz: Ein einzelner fehlerhafter Post darf nie den Versand aller anderen aufhalten. Jeder Post wird
 * für sich abgesichert; was schiefgeht, landet im Verlauf und als Benachrichtigung – nie still im Nichts.
 */
class DispatchService {
	private const LOCK_KEY = DispatchHealth::LOCK_KEY;
	private const RETRY_DELAYS = [60, 300, 900, 1800, 3600];

	public function __construct(
		private PostMapper $posts,
		private LogEntryMapper $log,
		private PostService $postService,
		private SenderService $sender,
		private SettingsService $settings,
		private ILockingProvider $locking,
		private NotificationService $notifications,
		private ChannelService $channels,
		private AccessService $access,
		private AfterSendService $afterSend,
		private DispatchHealth $health,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param IJob|null $job der laufende Hintergrundjob – wird nach einem harten Abbruch sofort wieder freigegeben
	 * @return array{sent:int,failed:int,retry:int,skipped:int,locked:bool}
	 */
	public function runDue(?int $now = null, ?IJob $job = null): array {
		$stats = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'skipped' => 0, 'locked' => false];
		try {
			$this->locking->acquireLock(self::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE, 'Telegram-Planer Versand');
		} catch (LockedException) {
			// Hängt die Sperre nach einem Absturz, gibt die Prüfung sie frei; der nächste Lauf versendet dann wieder
			if ($this->health->releaseStaleLock()) {
				$this->logger->warning('Telegram-Planer: hängende Versandsperre nach einem Abbruch freigegeben.', ['app' => Application::APP_ID]);
			}
			$stats['locked'] = true;
			return $stats;
		}
		$this->health->arm($job);

		try {
			$deadline = time() + 240;
			$seen = [];
			do {
				$now = $now ?? time();
				$due = $this->posts->findDue($now, 25);
				$fresh = 0;
				foreach ($due as $post) {
					$id = (int)$post->getId();
					if (isset($seen[$id . ':' . $post->getNextRun()])) {
						// derselbe Termin kam schon dran und ließ sich nicht weiterschieben
						continue;
					}
					$seen[$id . ':' . $post->getNextRun()] = true;
					$fresh++;
					$expected = (int)$post->getNextRun();
					$this->health->current($post);
					try {
						$result = $this->process($post, $now);
						if ($result !== null) {
							$stats[$result]++;
						}
					} catch (\Throwable $e) {
						$this->quarantine($post, $expected, $now, $e);
						$stats['failed']++;
					}
					$this->health->current(null);
				}
				$now = null;
			} while (count($due) === 25 && $fresh > 0 && time() < $deadline);
		} finally {
			$this->health->disarm();
			$this->locking->releaseLock(self::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE);
			$this->health->lockReleased();
		}
		return $stats;
	}

	/**
	 * @return 'sent'|'failed'|'retry'|'skipped'|null
	 */
	private function process(Post $post, int $now): ?string {
		$expected = (int)$post->getNextRun();
		$isRetry = $post->getRetryOccurrence() !== null;
		$occurrence = $isRetry ? (int)$post->getRetryOccurrence() : $expected;
		$window = $this->settings->getCatchupMinutes() * 60;
		$floor = max($occurrence, $now - $window);

		// Verpasster Termin außerhalb des Nachholfensters
		if (!$isRetry && $occurrence < $now - $window) {
			$next = $this->postService->safeNext($post, $floor);
			if (!$this->posts->claim($post->getId(), $expected, $next)) {
				return null;
			}
			$post->setNextRun($next);
			$post->setLastStatus(LogEntry::STATUS_SKIPPED);
			$post->setLastError('Termin verpasst – außerhalb des Nachholfensters.');
			$this->posts->update($post);
			$minutes = intdiv($window, 60);
			$this->safely(fn () => $this->writeLog($post, null, $occurrence, LogEntry::STATUS_SKIPPED, null,
				"Termin verpasst, weil der Server oder Cron zu diesem Zeitpunkt nicht lief. Nachgeholt wird nur innerhalb von $minutes Minuten."));
			return 'skipped';
		}

		// Freigabe fehlt: Termin überspringen
		try {
			$channel = $this->channels->getById((int)$post->getChannelId());
		} catch (NotFoundException) {
			$channel = null;
		}
		if ($channel !== null && !$this->postService->isCleared($post, $channel)) {
			$next = $this->postService->safeNext($post, $floor);
			if (!$this->posts->claim($post->getId(), $expected, $next)) {
				return null;
			}
			$post->setNextRun($next);
			$post->setLastStatus(LogEntry::STATUS_SKIPPED);
			$post->setLastError('Nicht gesendet: Der Post war zum Termin nicht freigegeben.');
			$this->posts->update($post);
			$this->safely(fn () => $this->writeLog($post, $channel->getName(), $occurrence, LogEntry::STATUS_SKIPPED, null,
				'Nicht gesendet, weil der Post zum Termin nicht freigegeben war.'));
			$this->safely(fn () => $this->notifications->notify(
				array_merge([$post->getUserId()], $this->access->usersWithRole($channel, AccessService::MODERATOR)),
				'skipped_unapproved',
				[],
				$post,
			));
			return 'skipped';
		}

		// Termin beanspruchen, damit parallel laufende Prozesse nicht doppelt senden
		$nextIfFailed = $this->postService->safeNext($post, $floor);
		if (!$this->posts->claim($post->getId(), $expected, $nextIfFailed)) {
			return null;
		}

		try {
			$result = $this->sender->send($post, $occurrence, $post->getRunCount() + 1);
		} catch (TelegramException $e) {
			if ($e->isRetryable() && $post->getRetryCount() < $this->settings->getMaxRetries()) {
				$delay = self::RETRY_DELAYS[min($post->getRetryCount(), count(self::RETRY_DELAYS) - 1)];
				$delay = max($delay, (int)$e->getRetryAfter() + 5);
				$post->setNextRun($now + $delay);
				$post->setRetryCount($post->getRetryCount() + 1);
				$post->setRetryOccurrence($occurrence);
				$post->setLastStatus(LogEntry::STATUS_RETRY);
				$post->setLastError(self::clip($e->getMessage()));
				$this->posts->update($post);
				$this->safely(fn () => $this->writeLog($post, null, $occurrence, LogEntry::STATUS_RETRY, null,
					$e->getMessage() . ' – neuer Versuch in ' . (int)ceil($delay / 60) . ' Min.'));
				return 'retry';
			}
			$this->fail($post, $now, $occurrence, $nextIfFailed, $e->getMessage());
			return 'failed';
		} catch (ValidationException|NotFoundException $e) {
			$this->fail($post, $now, $occurrence, $nextIfFailed, $e->getMessage());
			return 'failed';
		} catch (\Throwable $e) {
			$this->logger->error('Telegram-Planer: unerwarteter Fehler beim Senden von Post ' . $post->getId(), ['app' => Application::APP_ID, 'exception' => $e]);
			$this->fail($post, $now, $occurrence, $nextIfFailed, 'Interner Fehler: ' . $e->getMessage());
			return 'failed';
		}

		// Ab hier ist die Nachricht in Telegram. Was jetzt noch schiefgeht, darf nicht als „nicht gesendet“ gelten.
		try {
			$post->setRunCount($post->getRunCount() + 1);
			$post->setNextRun($this->postService->safeNext($post, $floor));
			$post->setLastRun($now);
			$post->setLastStatus(LogEntry::STATUS_OK);
			$post->setLastError($result['note'] !== null ? self::clip($result['note']) : null);
			$post->setRetryCount(0);
			$post->setRetryOccurrence(null);
			if ($result['rotation'] !== [] || $post->getRotation() !== null) {
				$post->setRotation(json_encode($result['rotation']));
			}
			$this->posts->update($post);
		} catch (\Throwable $e) {
			$this->logger->error('Telegram-Planer: Post ' . $post->getId() . ' wurde gesendet, der Stand ließ sich aber nicht speichern.', ['app' => Application::APP_ID, 'exception' => $e]);
		}
		try {
			$this->afterSend->success($post, $occurrence, $result, false, null);
		} catch (\Throwable $e) {
			$this->logger->error('Telegram-Planer: Post ' . $post->getId() . ' wurde gesendet, die Nachbereitung schlug fehl.', ['app' => Application::APP_ID, 'exception' => $e]);
		}
		return 'sent';
	}

	private function fail(Post $post, int $now, int $occurrence, ?int $next, string $message): void {
		$post->setNextRun($next);
		$post->setLastRun($now);
		$post->setLastStatus(LogEntry::STATUS_ERROR);
		$post->setLastError(self::clip($message));
		$post->setRetryCount(0);
		$post->setRetryOccurrence(null);
		$this->posts->update($post);
		$this->safely(fn () => $this->writeLog($post, null, $occurrence, LogEntry::STATUS_ERROR, null, $message));
		$this->safely(function () use ($post, $message) {
			$recipients = [$post->getUserId()];
			try {
				$channel = $this->channels->getById((int)$post->getChannelId());
				$recipients = array_merge($recipients, $this->access->usersWithRole($channel, AccessService::MODERATOR));
			} catch (NotFoundException) {
				// Kanal gelöscht: nur die Autorin/den Autor benachrichtigen
			}
			$this->notifications->notify($recipients, 'send_failed', ['error' => mb_substr($message, 0, 500)], $post);
		});
	}

	/**
	 * Unerwarteter Fehler außerhalb des eigentlichen Sendens (z. B. Termin nicht berechenbar, Datenbankfehler).
	 * Der Post wird weitergeschoben, damit er beim nächsten Lauf nicht wieder alle anderen aufhält.
	 */
	private function quarantine(Post $post, int $expected, int $now, \Throwable $e): void {
		$this->logger->error('Telegram-Planer: Versand von Post ' . $post->getId() . ' abgebrochen', ['app' => Application::APP_ID, 'exception' => $e]);
		$message = 'Interner Fehler beim Versand: ' . $e->getMessage();
		try {
			$fresh = $this->posts->findById((int)$post->getId());
		} catch (\Throwable) {
			return;
		}
		$moved = true;
		if ($fresh->getNextRun() !== null && (int)$fresh->getNextRun() === $expected) {
			// Termin noch nicht beansprucht: auf den nächsten Termin schieben, notfalls anhalten
			$next = null;
			try {
				$window = $this->settings->getCatchupMinutes() * 60;
				$next = $this->postService->computeNext($fresh, max($expected, $now - $window));
			} catch (\Throwable) {
				$message .= ' Der nächste Termin ließ sich nicht berechnen; der Post wurde angehalten. Bitte den Zeitplan prüfen und neu speichern.';
			}
			$moved = $this->safely(fn () => $this->posts->claim((int)$fresh->getId(), $expected, $next)) === true;
			if ($moved) {
				$fresh->setNextRun($next);
			}
		}
		if (!$moved) {
			return;
		}
		$this->safely(function () use ($fresh, $message) {
			$fresh->setLastStatus(LogEntry::STATUS_ERROR);
			$fresh->setLastError(self::clip($message));
			$fresh->setRetryCount(0);
			$fresh->setRetryOccurrence(null);
			$this->posts->update($fresh);
		});
		$this->safely(fn () => $this->writeLog($fresh, null, $expected, LogEntry::STATUS_ERROR, null, $message));
		$this->safely(fn () => $this->notifications->notify([$fresh->getUserId()], 'send_failed', ['error' => mb_substr($message, 0, 500)], $fresh));
	}

	private function safely(callable $fn): mixed {
		try {
			return $fn();
		} catch (\Throwable $e) {
			$this->logger->warning('Telegram-Planer: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return null;
		}
	}

	private static function clip(string $text): string {
		return mb_substr($text, 0, 2000);
	}

	private function writeLog(Post $post, ?string $channelName, int $occurrence, string $status, ?int $messageId, ?string $error, ?string $detail = null): void {
		$entry = new LogEntry();
		$entry->setUserId($post->getUserId());
		$entry->setPostId($post->getId());
		$entry->setChannelId($post->getChannelId());
		$entry->setPostTitle($post->getTitle());
		$entry->setChannelName($channelName);
		$entry->setOccurrence($occurrence);
		$entry->setSentAt(time());
		$entry->setStatus($status);
		$entry->setMessageId($messageId);
		$entry->setError($error !== null && $error !== '' ? mb_substr($error, 0, 2000) : null);
		$entry->setDetail($detail !== null ? mb_substr($detail, 0, 500) : null);
		$entry->setManual(false);
		$this->log->insert($entry);
	}
}
