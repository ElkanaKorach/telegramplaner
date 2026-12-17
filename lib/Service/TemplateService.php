<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Store;
use OCP\IGroupManager;

/**
 * Vorlagen mit Eingabefeldern: Felder stehen als [[Name]] im Text und Titel.
 * Felder mit „Datum“ bzw. „Uhrzeit“ im Namen setzen auch den Termin.
 */
class TemplateService {
	private const TABLE = 'tgp_templates';
	/** Felder des Posts, die eine Vorlage enthalten kann */
	private const KEYS = ['title', 'channelId', 'content', 'parseMode', 'mediaPath', 'mediaFileId', 'mediaType', 'silent', 'protect',
		'disablePreview', 'pin', 'verseCollectionId', 'verseMode', 'poolCollectionId', 'poolMode', 'options', 'seriesId', 'schedule'];

	public function __construct(
		private Store $store,
		private AccessService $access,
		private IGroupManager $groupManager,
	) {
	}

	public function list(string $userId): array {
		return array_map(fn ($r) => $this->format($r, $userId), $this->store->select(self::TABLE, [], ['name' => 'ASC']));
	}

	/**
	 * @throws NotFoundException
	 */
	public function get(int $id, string $userId): array {
		$row = $this->store->one(self::TABLE, ['id' => $id]);
		if ($row === null) {
			throw new NotFoundException('Vorlage nicht gefunden.');
		}
		return $this->format($row, $userId);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function save(string $userId, array $input): array {
		$name = trim((string)($input['name'] ?? ''));
		if ($name === '') {
			throw new ValidationException('Bitte einen Namen für die Vorlage angeben.');
		}
		$post = array_intersect_key(is_array($input['post'] ?? null) ? $input['post'] : [], array_flip(self::KEYS));
		$fieldTypes = is_array($input['fieldTypes'] ?? null) ? $input['fieldTypes'] : [];
		$data = ['post' => $post, 'fieldTypes' => $fieldTypes];
		$id = (int)($input['id'] ?? 0);
		if ($id > 0) {
			$row = $this->store->one(self::TABLE, ['id' => $id]);
			if ($row === null) {
				throw new NotFoundException('Vorlage nicht gefunden.');
			}
			if (!$this->canEdit($row, $userId)) {
				throw new ValidationException('Diese Vorlage kann nur die Person ändern, die sie angelegt hat.');
			}
			$this->store->update(self::TABLE, ['id' => $id], ['name' => mb_substr($name, 0, 255), 'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'updated_at' => time()]);
		} else {
			$id = $this->store->insert(self::TABLE, [
				'user_id' => $userId,
				'name' => mb_substr($name, 0, 255),
				'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
				'created_at' => time(),
				'updated_at' => time(),
			]);
		}
		return $this->get($id, $userId);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function delete(int $id, string $userId): void {
		$row = $this->store->one(self::TABLE, ['id' => $id]);
		if ($row === null) {
			throw new NotFoundException('Vorlage nicht gefunden.');
		}
		if (!$this->canEdit($row, $userId)) {
			throw new ValidationException('Diese Vorlage kann nur die Person löschen, die sie angelegt hat.');
		}
		$this->store->delete(self::TABLE, ['id' => $id]);
	}

	/**
	 * Felder [[Name]] aus Titel und Text, mit Art (text, textarea, date, time).
	 */
	public static function fields(array $post, array $types = []): array {
		$found = [];
		foreach ([(string)($post['title'] ?? ''), (string)($post['content'] ?? '')] as $text) {
			if (preg_match_all('/\[\[([^\[\]]{1,40})\]\]/u', $text, $m)) {
				foreach ($m[1] as $name) {
					$name = trim($name);
					if ($name !== '' && !isset($found[$name])) {
						$lower = mb_strtolower($name);
						$type = $types[$name] ?? (str_contains($lower, 'datum') ? 'date' : (str_contains($lower, 'uhrzeit') || str_contains($lower, 'beginn') ? 'time' : 'text'));
						$found[$name] = ['name' => $name, 'type' => $type];
					}
				}
			}
		}
		return array_values($found);
	}

	private function canEdit(array $row, string $userId): bool {
		return $row['user_id'] === $userId || $this->groupManager->isAdmin($userId);
	}

	private function format(array $row, string $userId): array {
		$data = json_decode((string)$row['data'], true) ?: [];
		$post = (array)($data['post'] ?? []);
		return [
			'id' => (int)$row['id'],
			'name' => $row['name'],
			'ownerId' => $row['user_id'],
			'ownerName' => $this->access->displayName($row['user_id']),
			'canEdit' => $this->canEdit($row, $userId),
			'post' => $post,
			'fields' => self::fields($post, (array)($data['fieldTypes'] ?? [])),
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
