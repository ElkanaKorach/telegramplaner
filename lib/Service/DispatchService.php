<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Telegram\TelegramException;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Versendet fällige Posts. Wird vom Hintergrundjob und vom occ-Befehl aufgerufen.
 */
class DispatchService {
	private const LOCK_KEY = 'telegramplaner/dispatch';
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
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{sent:int,failed:int,retry:int,skipped:int,locked:bool}
	 */
	public function runDue(?int $now = null): array {
		$stats = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'skipped' => 0, 'locked' => false];
		try {
			$this->locking->acquireLock(self::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE, 'Telegram-Planer Versand');
		} catch (LockedException) {
			$stats['locked'] = true;
			return $stats;
		}

		try {
			$deadline = time() + 240;
			do {
				$now = $now ?? time();
				$due = $this->posts->findDue($now, 25);
				foreach ($due as $post) {
					$result = $this->process($post, $now);
					if ($result !== null) {
						$stats[$result]++;
					}
				}
				$now = null;
			} while (count($due) === 25 && time() < $deadline);
		} finally {
			$this->locking->releaseLock(self::LOCK_KEY, ILockingProvider::LOCK_EXCLUSIVE);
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
			$this->writeLog($post, null, $occurrence, LogEntry::STATUS_SKIPPED, null,
				"Termin verpasst, weil der Server oder Cron zu diesem Zeitpunkt nicht lief. Nachgeholt wird nur innerhalb von $minutes Minuten.");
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
			$this->writeLog($post, $channel->getName(), $occurrence, LogEntry::STATUS_SKIPPED, null,
				'Nicht gesendet, weil der Post zum Termin nicht freigegeben war.');
			$this->notifications->notify(
				array_merge([$post->getUserId()], $this->access->usersWithRole($channel, AccessService::MODERATOR)),
				'skipped_unapproved',
				[],
				$post,
			);
			return 'skipped';
		}

		// Termin beanspruchen, damit parallel laufende Prozesse nicht doppelt senden
		$nextIfFailed = $this->postService->safeNext($post, $floor);
		if (!$this->posts->claim($post->getId(), $expected, $nextIfFailed)) {
			return null;
		}

		try {
			$result = $this->sender->send($post, $occurrence, $post->getRunCount() + 1);
			$post->setRunCount($post->getRunCount() + 1);
			$post->setNextRun($this->postService->safeNext($post, $floor));
			$post->setLastRun($now);
			$post->setLastStatus(LogEntry::STATUS_OK);
			$post->setLastError($result['note']);
			$post->setRetryCount(0);
			$post->setRetryOccurrence(null);
			if ($result['rotation'] !== [] || $post->getRotation() !== null) {
				$post->setRotation(json_encode($result['rotation']));
			}
			$this->posts->update($post);
			$this->afterSend->success($post, $occurrence, $result, false, null);
			return 'sent';
		} catch (TelegramException $e) {
			if ($e->isRetryable() && $post->getRetryCount() < $this->settings->getMaxRetries()) {
				$delay = self::RETRY_DELAYS[min($post->getRetryCount(), count(self::RETRY_DELAYS) - 1)];
				$delay = max($delay, (int)$e->getRetryAfter() + 5);
				$post->setNextRun($now + $delay);
				$post->setRetryCount($post->getRetryCount() + 1);
				$post->setRetryOccurrence($occurrence);
				$post->setLastStatus(LogEntry::STATUS_RETRY);
				$post->setLastError($e->getMessage());
				$this->posts->update($post);
				$this->writeLog($post, null, $occurrence, LogEntry::STATUS_RETRY, null,
					$e->getMessage() . ' – neuer Versuch in ' . (int)ceil($delay / 60) . ' Min.');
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
	}

	private function fail(Post $post, int $now, int $occurrence, ?int $next, string $message): void {
		$post->setNextRun($next);
		$post->setLastRun($now);
		$post->setLastStatus(LogEntry::STATUS_ERROR);
		$post->setLastError($message);
		$post->setRetryCount(0);
		$post->setRetryOccurrence(null);
		$this->posts->update($post);
		$this->writeLog($post, null, $occurrence, LogEntry::STATUS_ERROR, null, $message);
		$recipients = [$post->getUserId()];
		try {
			$channel = $this->channels->getById((int)$post->getChannelId());
			$recipients = array_merge($recipients, $this->access->usersWithRole($channel, AccessService::MODERATOR));
		} catch (NotFoundException) {
			// Kanal gelöscht: nur die Autorin/den Autor benachrichtigen
		}
		$this->notifications->notify($recipients, 'send_failed', ['error' => mb_substr($message, 0, 500)], $post);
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
		$entry->setDetail($detail);
		$entry->setManual(false);
		$this->log->insert($entry);
	}
}
