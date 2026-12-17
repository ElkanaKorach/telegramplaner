<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Store;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;

/**
 * Änderungsverlauf (frühere Fassungen) und Papierkorb (30 Tage) für Posts.
 */
class VersionService {
	private const VERSIONS = 'tgp_versions';
	private const TRASH = 'tgp_trash';
	private const KEEP_VERSIONS = 50;
	public const TRASH_DAYS = 30;
	/** Felder einer Fassung, die wiederhergestellt werden können */
	private const FIELDS = ['title', 'channelId', 'content', 'parseMode', 'mediaPath', 'mediaFileId', 'mediaType', 'mediaOwner',
		'silent', 'protect', 'disablePreview', 'pin', 'enabled', 'verseCollectionId', 'verseMode', 'poolCollectionId', 'poolMode',
		'options', 'seriesId', 'schedule'];

	public function __construct(
		private Store $store,
		private PostMapper $posts,
		private AccessService $access,
		private IDBConnection $db,
	) {
	}

	/** Stand vor einer Änderung sichern. */
	public function snapshot(Post $post): void {
		$data = [];
		foreach (self::FIELDS as $f) {
			$data[$f] = $post->{'get' . ucfirst($f)}();
		}
		$this->store->insert(self::VERSIONS, [
			'post_id' => (int)$post->getId(),
			'user_id' => $post->getUpdatedBy() ?? $post->getUserId(),
			'created_at' => (int)($post->getUpdatedAt() ?: time()),
			'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
		]);
		$old = $this->store->select(self::VERSIONS, ['post_id' => (int)$post->getId()], ['id' => 'DESC'], null, self::KEEP_VERSIONS, ['id']);
		if ($old !== []) {
			$this->store->delete(self::VERSIONS, ['id' => ['in', array_map(static fn ($r) => (int)$r['id'], $old)]]);
		}
	}

	public function list(int $postId): array {
		$out = [];
		foreach ($this->store->select(self::VERSIONS, ['post_id' => $postId], ['id' => 'DESC']) as $r) {
			$data = json_decode((string)$r['data'], true) ?: [];
			$out[] = [
				'id' => (int)$r['id'],
				'createdAt' => (int)$r['created_at'],
				'userId' => $r['user_id'],
				'userName' => $this->access->displayName($r['user_id']),
				'title' => (string)($data['title'] ?? ''),
				'content' => (string)($data['content'] ?? ''),
				'parseMode' => (string)($data['parseMode'] ?? 'HTML'),
				'mediaPath' => $data['mediaPath'] ?? null,
				'schedule' => json_decode((string)($data['schedule'] ?? ''), true) ?: [],
			];
		}
		return $out;
	}

	/**
	 * Daten einer Fassung im Format der Bearbeitung.
	 *
	 * @throws NotFoundException
	 */
	public function restoreData(int $postId, int $versionId): array {
		$row = $this->store->one(self::VERSIONS, ['id' => $versionId, 'post_id' => $postId]);
		if ($row === null) {
			throw new NotFoundException('Diese Fassung gibt es nicht mehr.');
		}
		$d = json_decode((string)$row['data'], true) ?: [];
		return [
			'title' => $d['title'] ?? '',
			'channelId' => $d['channelId'] ?? null,
			'content' => $d['content'] ?? '',
			'parseMode' => $d['parseMode'] ?? 'HTML',
			'mediaPath' => $d['mediaPath'] ?? null,
			'mediaFileId' => $d['mediaFileId'] ?? null,
			'mediaType' => $d['mediaType'] ?? 'auto',
			'silent' => (bool)($d['silent'] ?? false),
			'protect' => (bool)($d['protect'] ?? false),
			'disablePreview' => (bool)($d['disablePreview'] ?? false),
			'pin' => (bool)($d['pin'] ?? false),
			'verseCollectionId' => $d['verseCollectionId'] ?? null,
			'verseMode' => $d['verseMode'] ?? 'day',
			'poolCollectionId' => $d['poolCollectionId'] ?? null,
			'poolMode' => $d['poolMode'] ?? 'shuffle',
			'options' => json_decode((string)($d['options'] ?? ''), true) ?: [],
			'seriesId' => $d['seriesId'] ?? null,
			'schedule' => json_decode((string)($d['schedule'] ?? ''), true) ?: [],
		];
	}

	// ---- Papierkorb ---------------------------------------------------------------

	public function trash(Post $post, string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('tgp_posts')->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$post->getId())));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		$this->store->insert(self::TRASH, [
			'post_id' => (int)$post->getId(),
			'channel_id' => $post->getChannelId(),
			'title' => mb_substr($post->getTitle(), 0, 255),
			'data' => json_encode($row ?: [], JSON_UNESCAPED_UNICODE),
			'deleted_at' => time(),
			'deleted_by' => $userId,
		]);
	}

	public function trashList(string $userId): array {
		$channelIds = $this->access->channelIds($userId);
		if ($channelIds === []) {
			return [];
		}
		$out = [];
		foreach ($this->store->select(self::TRASH, ['channel_id' => ['in', $channelIds]], ['deleted_at' => 'DESC']) as $r) {
			$data = json_decode((string)$r['data'], true) ?: [];
			$out[] = [
				'id' => (int)$r['id'],
				'postId' => (int)$r['post_id'],
				'channelId' => (int)$r['channel_id'],
				'title' => $r['title'],
				'content' => mb_substr((string)($data['content'] ?? ''), 0, 300),
				'deletedAt' => (int)$r['deleted_at'],
				'deletedBy' => $r['deleted_by'],
				'deletedByName' => $this->access->displayName($r['deleted_by']),
				'purgeAt' => (int)$r['deleted_at'] + self::TRASH_DAYS * 86400,
			];
		}
		return $out;
	}

	/**
	 * Gelöschten Post zurückholen (mit seiner ursprünglichen ID, damit Verlauf und Kommentare wieder passen).
	 *
	 * @throws NotFoundException|ValidationException
	 */
	public function restore(int $trashId, string $userId): Post {
		$row = $this->store->one(self::TRASH, ['id' => $trashId]);
		if ($row === null || !isset($this->access->rolesFor($userId)[(int)$row['channel_id']])) {
			throw new NotFoundException('Dieser Eintrag ist nicht mehr im Papierkorb.');
		}
		$data = json_decode((string)$row['data'], true) ?: [];
		if ($data === []) {
			throw new ValidationException('Der Post kann nicht wiederhergestellt werden.');
		}
		$source = Post::fromRow($data);
		$post = new Post();
		foreach ($source->getFieldTypes() as $field => $type) {
			$value = $source->{'get' . ucfirst($field)}();
			if ($value !== null) {
				$post->{'set' . ucfirst($field)}($value);
			}
		}
		try {
			$this->posts->findById((int)$row['post_id']);
			// ID ist vergeben: als neuer Post anlegen
			$post = Post::fromRow(array_diff_key($data, ['id' => 1]));
			$copy = new Post();
			foreach ($post->getFieldTypes() as $field => $type) {
				if ($field === 'id') {
					continue;
				}
				$value = $post->{'get' . ucfirst($field)}();
				if ($value !== null) {
					$copy->{'set' . ucfirst($field)}($value);
				}
			}
			$post = $copy;
		} catch (DoesNotExistException) {
		}
		$post->setEnabled(false);
		$post->setUpdatedBy($userId);
		$post->setUpdatedAt(time());
		$post = $this->posts->insert($post);
		$this->store->delete(self::TRASH, ['id' => $trashId]);
		return $post;
	}

	/** Endgültig löschen: abgelaufene Einträge und alles, was zum Post gehört. */
	public function purge(?int $trashId = null): int {
		$where = $trashId !== null ? ['id' => $trashId] : ['deleted_at' => ['<', time() - self::TRASH_DAYS * 86400]];
		$rows = $this->store->select(self::TRASH, $where);
		foreach ($rows as $r) {
			$postId = (int)$r['post_id'];
			try {
				$this->posts->findById($postId);
				// ID wurde neu vergeben: zugehörige Daten gehören jetzt zu diesem Post
			} catch (DoesNotExistException) {
				foreach (['tgp_versions', 'tgp_comments', 'tgp_approvals', 'tgp_editing'] as $table) {
					$this->store->delete($table, ['post_id' => $postId]);
				}
			}
			$this->store->delete(self::TRASH, ['id' => (int)$r['id']]);
		}
		return count($rows);
	}

	/**
	 * @throws NotFoundException
	 */
	public function purgeOne(int $trashId, string $userId): void {
		$row = $this->store->one(self::TRASH, ['id' => $trashId]);
		if ($row === null || !AccessService::atLeast($this->access->rolesFor($userId)[(int)$row['channel_id']] ?? null, AccessService::MODERATOR)) {
			throw new NotFoundException('Endgültig löschen dürfen Personen mit Freigaberecht.');
		}
		$this->purge($trashId);
	}
}
