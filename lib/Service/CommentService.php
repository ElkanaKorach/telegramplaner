<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Store;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Kommentare im Team und Hinweis, wer einen Post gerade bearbeitet.
 */
class CommentService {
	private const COMMENTS = 'tgp_comments';
	private const EDITING = 'tgp_editing';
	/** Sekunden, die eine Bearbeitung als „gerade“ gilt */
	private const EDITING_WINDOW = 75;

	public function __construct(
		private Store $store,
		private PostMapper $posts,
		private AccessService $access,
		private NotificationService $notifications,
		private ChannelService $channels,
		private ApprovalService $approvals,
	) {
	}

	/**
	 * @throws NotFoundException
	 */
	private function post(int $postId, string $userId): Post {
		try {
			$post = $this->posts->findById($postId);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Post nicht gefunden.');
		}
		if ($post->getChannelId() === null || !isset($this->access->rolesFor($userId)[$post->getChannelId()])) {
			throw new NotFoundException('Post nicht gefunden.');
		}
		return $post;
	}

	public function list(int $postId, string $userId): array {
		$this->post($postId, $userId);
		return array_map(fn ($r) => [
			'id' => (int)$r['id'],
			'userId' => $r['user_id'],
			'userName' => $this->access->displayName($r['user_id']),
			'text' => $r['text'],
			'createdAt' => (int)$r['created_at'],
			'own' => $r['user_id'] === $userId,
		], $this->store->select(self::COMMENTS, ['post_id' => $postId], ['created_at' => 'ASC']));
	}

	/**
	 * @throws NotFoundException|ValidationException
	 */
	public function add(int $postId, string $userId, string $text): array {
		$post = $this->post($postId, $userId);
		$text = trim($text);
		if ($text === '') {
			throw new ValidationException('Bitte einen Kommentar schreiben.');
		}
		$text = mb_substr($text, 0, 4000);
		$this->store->insert(self::COMMENTS, ['post_id' => $postId, 'user_id' => $userId, 'created_at' => time(), 'text' => $text]);
		// Autorin/Autor, letzte Bearbeitung, wer zuletzt freigegeben oder abgelehnt hat, alle, die schon kommentiert haben,
		// und bei offener Freigabe die Personen der aktuellen Stufe
		$recipients = [$post->getUserId(), (string)$post->getUpdatedBy(), (string)$post->getApprovedBy()];
		if ($post->getApproval() === Post::PENDING && $post->getChannelId() !== null) {
			try {
				$channel = $this->channels->getById($post->getChannelId());
				$recipients = array_merge($recipients, $this->approvals->stageMembers($channel, $this->approvals->currentStage($post)));
			} catch (\Throwable) {
			}
		}
		foreach ($this->store->select(self::COMMENTS, ['post_id' => $postId]) as $r) {
			$recipients[] = $r['user_id'];
		}
		$this->notifications->notify($recipients, 'comment', [
			'by' => $this->access->displayName($userId),
			'text' => mb_substr($text, 0, 300),
		], $post, $userId);
		return $this->list($postId, $userId);
	}

	/**
	 * @throws NotFoundException|ValidationException
	 */
	public function delete(int $postId, int $commentId, string $userId): array {
		$this->post($postId, $userId);
		$row = $this->store->one(self::COMMENTS, ['id' => $commentId, 'post_id' => $postId]);
		if ($row === null || $row['user_id'] !== $userId) {
			throw new ValidationException('Nur eigene Kommentare können gelöscht werden.');
		}
		$this->store->delete(self::COMMENTS, ['id' => $commentId]);
		return $this->list($postId, $userId);
	}

	public function count(int $postId): int {
		return $this->store->count(self::COMMENTS, ['post_id' => $postId]);
	}

	/**
	 * Melden, dass der Benutzer den Post gerade bearbeitet; liefert die anderen, die ihn ebenfalls offen haben.
	 *
	 * @throws NotFoundException
	 */
	public function editing(int $postId, string $userId, bool $active = true): array {
		$post = $this->post($postId, $userId);
		$this->store->delete(self::EDITING, ['post_id' => $postId, 'user_id' => $userId]);
		if ($active) {
			$this->store->insert(self::EDITING, ['post_id' => $postId, 'user_id' => $userId, 'seen_at' => time()]);
		}
		$others = [];
		foreach ($this->store->select(self::EDITING, ['post_id' => $postId, 'seen_at' => ['>=', time() - self::EDITING_WINDOW]]) as $r) {
			if ($r['user_id'] !== $userId) {
				$others[$r['user_id']] = ['userId' => $r['user_id'], 'name' => $this->access->displayName($r['user_id']), 'since' => (int)$r['seen_at']];
			}
		}
		return [
			'others' => array_values($others),
			'updatedAt' => (int)$post->getUpdatedAt(),
			'updatedBy' => $post->getUpdatedBy(),
			'updatedByName' => $this->access->displayName($post->getUpdatedBy()),
		];
	}

	public function cleanupEditing(): void {
		$this->store->delete(self::EDITING, ['seen_at' => ['<', time() - 3600]]);
	}
}
