<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Controller;

use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Service\ApprovalService;
use OCA\TelegramPlaner\Service\ChannelService;
use OCA\TelegramPlaner\Service\CheckService;
use OCA\TelegramPlaner\Service\CommentService;
use OCA\TelegramPlaner\Service\NotFoundException;
use OCA\TelegramPlaner\Service\PollService;
use OCA\TelegramPlaner\Service\PostService;
use OCA\TelegramPlaner\Service\SenderService;
use OCA\TelegramPlaner\Service\TelegramLinkService;
use OCA\TelegramPlaner\Service\ValidationException;
use OCA\TelegramPlaner\Service\VersionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Zusammenarbeit an Posts: Vorschau, Prüfung, Kommentare, Bearbeitung, Fassungen, Papierkorb, Umfragen, Telegram-Verbindung.
 */
class TeamApiController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		?string $userId,
		private PostService $posts,
		private PostMapper $postMapper,
		private CheckService $checks,
		private CommentService $comments,
		private VersionService $versions,
		private ApprovalService $approvals,
		private ChannelService $channels,
		private PollService $polls,
		private SenderService $sender,
		private TelegramLinkService $links,
		private \OCA\TelegramPlaner\Service\AccessService $access,
		private \OCP\Files\IRootFolder $rootFolder,
	) {
		parent::__construct($request, $logger, $userId);
	}

	#[NoAdminRequired]
	public function preview(): JSONResponse {
		return $this->handle(fn () => $this->posts->previewDraft($this->userId, $this->body()));
	}

	#[NoAdminRequired]
	public function check(): JSONResponse {
		return $this->handle(function () {
			$body = $this->body();
			$post = $this->posts->transient($this->userId, $body);
			return $this->checks->check($post, $this->posts->previewOccurrence($post), (bool)($body['checkLinks'] ?? true));
		});
	}

	/** Versbild für die Vorschau (JPEG als Data-URL) oder zum Speichern in den eigenen Dateien. */
	#[NoAdminRequired]
	public function verseImage(): JSONResponse {
		return $this->handle(function () {
			$body = $this->body();
			$post = $this->posts->transient($this->userId, $body);
			$occurrence = $this->posts->previewOccurrence($post);
			$sel = $this->sender->selectBlocks($post, $occurrence, true);
			if ($sel->verse === null) {
				throw new ValidationException('Für ein Versbild bitte unter „Bausteine“ eine Versliste wählen.');
			}
			$channel = $post->getChannelId() !== null ? $this->channels->getById($post->getChannelId()) : null;
			$data = $this->sender->verseImage($post, $sel->verse, $this->sender->watermarkFor($post, $channel));
			if (!empty($body['save'])) {
				$folder = trim((string)(($post->option('verseImage') ?? [])['saveFolder'] ?? '')) ?: 'Telegram-Planer/Versbilder';
				$name = date('Y-m-d') . ' Versbild ' . str_replace([',', ' '], ['_', '_'], $sel->verse['reference']) . '.jpg';
				$userFolder = $this->rootFolder->getUserFolder($this->userId);
				$target = $userFolder->nodeExists(trim($folder, '/')) ? $userFolder->get(trim($folder, '/')) : $userFolder->newFolder(trim($folder, '/'));
				$target->newFile($name, $data);
				return ['path' => '/' . trim($folder, '/') . '/' . $name];
			}
			return ['image' => 'data:image/jpeg;base64,' . base64_encode($data), 'reference' => $sel->verse['reference']];
		});
	}

	// ---- Kommentare und gleichzeitiges Bearbeiten ------------------------------------

	#[NoAdminRequired]
	public function comments(int $id): JSONResponse {
		return $this->handle(fn () => $this->comments->list($id, $this->userId));
	}

	#[NoAdminRequired]
	public function addComment(int $id, string $text = ''): JSONResponse {
		return $this->handle(fn () => $this->comments->add($id, $this->userId, $text), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function deleteComment(int $id, int $commentId): JSONResponse {
		return $this->handle(fn () => $this->comments->delete($id, $commentId, $this->userId));
	}

	#[NoAdminRequired]
	public function editing(int $id, bool $active = true): JSONResponse {
		return $this->handle(fn () => $this->comments->editing($id, $this->userId, $active));
	}

	// ---- Fassungen, Freigabe-Verlauf, Papierkorb ---------------------------------------

	#[NoAdminRequired]
	public function versions(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$this->posts->get($id, $this->userId);
			return $this->versions->list($id);
		});
	}

	#[NoAdminRequired]
	public function version(int $id, int $versionId): JSONResponse {
		return $this->handle(function () use ($id, $versionId) {
			$this->posts->get($id, $this->userId);
			return $this->versions->restoreData($id, $versionId);
		});
	}

	#[NoAdminRequired]
	public function approvals(int $id): JSONResponse {
		return $this->handle(function () use ($id) {
			$post = $this->posts->get($id, $this->userId);
			$channel = $this->channels->getById((int)$post->getChannelId());
			$stages = $this->approvals->stages($channel);
			return [
				'stages' => array_map(fn ($s, $i) => [
					'name' => $s['name'],
					'members' => array_map(fn ($uid) => $this->access->displayName($uid), $this->approvals->stageMembers($channel, $i)),
				], $stages, array_keys($stages)),
				'current' => $this->approvals->currentStage($post),
				'history' => $this->approvals->history($post, $channel),
			];
		});
	}

	#[NoAdminRequired]
	public function trash(): JSONResponse {
		return $this->handle(fn () => $this->versions->trashList($this->userId));
	}

	#[NoAdminRequired]
	public function restore(int $trashId): JSONResponse {
		return $this->handle(fn () => $this->posts->get((int)$this->versions->restore($trashId, $this->userId)->getId(), $this->userId));
	}

	#[NoAdminRequired]
	public function purge(int $trashId): JSONResponse {
		return $this->handle(function () use ($trashId) {
			$this->versions->purgeOne($trashId, $this->userId);
			return ['ok' => true];
		});
	}

	// ---- Umfragen ------------------------------------------------------------------

	#[NoAdminRequired]
	public function polls(?int $postId = null): JSONResponse {
		return $this->handle(fn () => $this->polls->list($this->userId, $postId));
	}

	#[NoAdminRequired]
	public function savePolls(?int $postId = null): JSONResponse {
		return $this->handle(fn () => ['path' => $this->polls->saveToFiles($this->userId, $postId)]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function exportPolls(?int $postId = null): Response {
		if ($this->userId === null) {
			return new JSONResponse(['message' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}
		return new DataDownloadResponse($this->polls->csv(array_reverse($this->polls->list($this->userId, $postId))), 'Umfragen.csv', 'text/csv; charset=utf-8');
	}

	// ---- Telegram-Verbindung ---------------------------------------------------------

	#[NoAdminRequired]
	public function telegram(): JSONResponse {
		return $this->handle(fn () => $this->links->forUser($this->userId));
	}

	#[NoAdminRequired]
	public function telegramLink(string $botId = ''): JSONResponse {
		return $this->handle(fn () => $this->links->createCode($this->userId, $botId));
	}

	#[NoAdminRequired]
	public function telegramUnlink(string $botId): JSONResponse {
		return $this->handle(function () use ($botId) {
			$this->links->unlink($this->userId, $botId);
			return $this->links->forUser($this->userId);
		});
	}
}
