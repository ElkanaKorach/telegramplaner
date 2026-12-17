<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Service\AccessService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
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
