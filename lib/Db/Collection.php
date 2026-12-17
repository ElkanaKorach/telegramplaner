<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * Sammlung: Versliste (kind = verses) oder Zufallssammlung (kind = pool).
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getName()
 * @method void setName(string $name)
 * @method string getKind()
 * @method void setKind(string $kind)
 * @method string getSource()
 * @method void setSource(string $source)
 * @method string|null getTranslationLabel()
 * @method void setTranslationLabel(?string $translationLabel)
 * @method string|null getFolderPath()
 * @method void setFolderPath(?string $folderPath)
 * @method int|null getFolderId()
 * @method void setFolderId(?int $folderId)
 * @method bool|null getPairs()
 * @method void setPairs(?bool $pairs)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Collection extends Entity implements JsonSerializable {
	public const VERSES = 'verses';
	public const POOL = 'pool';
	public const SOURCE_LIST = 'list';
	public const SOURCE_FOLDER = 'folder';

	protected $userId = null;
	protected $name = null;
	protected $kind = null;
	protected $source = null;
	protected $translationLabel = null;
	protected $folderPath = null;
	protected $folderId = null;
	protected $pairs = null;
	protected $createdAt = 0;
	protected $updatedAt = 0;

	private array $extra = [];

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('name', 'string');
		$this->addType('kind', 'string');
		$this->addType('source', 'string');
		$this->addType('translationLabel', 'string');
		$this->addType('folderPath', 'string');
		$this->addType('folderId', 'integer');
		$this->addType('pairs', 'boolean');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function setExtra(array $extra): void {
		$this->extra = $extra + $this->extra;
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'ownerId' => $this->userId,
			'name' => $this->name,
			'kind' => $this->kind,
			'source' => $this->source,
			'translationLabel' => $this->translationLabel ?? '',
			'folderPath' => $this->folderPath,
			'folderId' => $this->folderId,
			'pairs' => (bool)$this->pairs,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		] + $this->extra;
	}
}
