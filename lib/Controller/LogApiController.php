<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\AppInfo\Application;
use OCA\TelegramPlaner\Service\AccessService;
use OCA\TelegramPlaner\Service\DispatchHealth;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class LogApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private LogEntryMapper $log,
		private AccessService $access,
		private DispatchHealth $health,
		private IConfig $config,
		private IGroupManager $groups,
	) {
		parent::__construct($request, $logger, $userId);
	}

	#[NoAdminRequired]
	public function index(int $limit = 50, int $offset = 0, ?int $postId = null, string $status = '', string $q = '', ?int $channelId = null): JSONResponse {
		return $this->handle(function () use ($limit, $offset, $postId, $status, $q, $channelId) {
			$limit = max(1, min(200, $limit));
			$offset = max(0, $offset);
			$status = in_array($status, ['ok', 'error', 'retry', 'skipped'], true) ? $status : null;
			$channelIds = $this->access->channelIds($this->userId);
			if ($channelId !== null) {
				$channelIds = in_array($channelId, $channelIds, true) ? [$channelId] : [];
			}
			$q = trim($q) !== '' ? mb_substr(trim($q), 0, 200) : null;
			$entries = $this->log->findForChannels($channelIds, $limit, $offset, $postId, $status, $q);
			foreach ($entries as $entry) {
				/** @var LogEntry $entry */
				$entry->setExtra(['actorName' => $this->access->displayName($entry->getActor())]);
			}
			return [
				'entries' => $entries,
				'total' => $this->log->countForChannels($channelIds, $postId, $status, $q),
			];
		});
	}

	/**
	 * Kurzer Zustand für die Hinweisleiste der App: Läuft der Versand, und was ist seit dem letzten Blick in den
	 * Verlauf schiefgegangen?
	 */
	#[NoAdminRequired]
	public function status(): JSONResponse {
		return $this->handle(function () {
			$seen = (int)$this->config->getUserValue($this->userId, Application::APP_ID, 'log_seen', '0');
			// Beim ersten Aufruf nicht die ganze Vergangenheit melden
			if ($seen === 0) {
				$seen = time() - 7 * 86400;
			}
			$channelIds = $this->access->channelIds($this->userId);
			$problems = $this->log->problemsSince($channelIds, $seen);
			$isAdmin = $this->groups->isAdmin($this->userId);
			$dispatch = ['ok' => true, 'message' => null];
			try {
				$health = $this->health->status();
				if (!$health['ok']) {
					$dispatch = [
						'ok' => false,
						'message' => $isAdmin
							? ($health['problems'][0] ?? 'Der Versand ist gestört.')
							: 'Geplante Posts werden zurzeit nicht gesendet. Bitte die Administration der Nextcloud informieren.',
						'overdue' => $health['overdue'],
					];
				}
			} catch (\Throwable) {
				// Zustand nicht ermittelbar: lieber nichts anzeigen als falsch warnen
			}
			return [
				'dispatch' => $dispatch,
				'isAdmin' => $isAdmin,
				'since' => $seen,
				'failed' => $problems['error'],
				'missed' => $problems['skipped'],
				'latest' => $problems['latest'] ?: null,
			];
		});
	}

	/**
	 * Verlauf angesehen: Zähler zurücksetzen.
	 */
	#[NoAdminRequired]
	public function seen(): JSONResponse {
		return $this->handle(function () {
			$this->config->setUserValue($this->userId, Application::APP_ID, 'log_seen', (string)time());
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	/**
	 * Löscht den Verlauf der Kanäle, deren Eigentümer der Benutzer ist.
	 */
	public function clear(): JSONResponse {
		return $this->handle(function () {
			$owned = array_keys(array_filter($this->access->rolesFor($this->userId), static fn (string $r) => $r === AccessService::OWNER));
			return ['deleted' => $this->log->deleteForChannels($owned)];
		});
	}
}
