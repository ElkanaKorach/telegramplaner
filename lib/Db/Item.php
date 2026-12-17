<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * Eintrag einer Sammlung: ein Vers (Stelle + Text) oder ein Text einer Zufallsliste.
 *
 * @method int getCollectionId()
 * @method void setCollectionId(int $collectionId)
 * @method int getPosition()
 * @method void setPosition(int $position)
 * @method string|null getReference()
 * @method void setReference(?string $reference)
 * @method string|null getRefKey()
 * @method void setRefKey(?string $refKey)
 * @method string|null getText()
 * @method void setText(?string $text)
 * @method bool|null getCustom()
 * @method void setCustom(bool $custom)
 * @method string|null getReference2()
 * @method void setReference2(?string $reference2)
 * @method string|null getRefKey2()
 * @method void setRefKey2(?string $refKey2)
 * @method string|null getText2()
 * @method void setText2(?string $text2)
 * @method bool|null getCustom2()
 * @method void setCustom2(?bool $custom2)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Item extends Entity implements JsonSerializable {
	protected $collectionId = null;
	protected $position = null;
	protected $reference = null;
	protected $refKey = null;
	protected $text = null;
	protected $custom = null;
	protected $reference2 = null;
	protected $refKey2 = null;
	protected $text2 = null;
	protected $custom2 = null;
	protected $createdAt = 0;

	public function __construct() {
		$this->addType('collectionId', 'integer');
		$this->addType('position', 'integer');
		$this->addType('reference', 'string');
		$this->addType('refKey', 'string');
		$this->addType('text', 'string');
		$this->addType('custom', 'boolean');
		$this->addType('reference2', 'string');
		$this->addType('refKey2', 'string');
		$this->addType('text2', 'string');
		$this->addType('custom2', 'boolean');
		$this->addType('createdAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'position' => (int)$this->position,
			'reference' => $this->reference,
			'text' => $this->text ?? '',
			'custom' => (bool)$this->custom,
			'reference2' => $this->reference2,
			'text2' => $this->text2,
			'custom2' => (bool)$this->custom2,
		];
	}
}
