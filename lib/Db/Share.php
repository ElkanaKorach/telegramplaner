<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Freigabe eines Kanals für einen Benutzer oder eine Gruppe.
 *
 * @method int getChannelId()
 * @method void setChannelId(int $channelId)
 * @method string getShareType()
 * @method void setShareType(string $shareType)
 * @method string getShareWith()
 * @method void setShareWith(string $shareWith)
 * @method string getRole()
 * @method void setRole(string $role)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Share extends Entity {
	public const TYPE_USER = 'user';
	public const TYPE_GROUP = 'group';

	protected $channelId = 0;
	protected $shareType = null;
	protected $shareWith = '';
	protected $role = null;
	protected $createdAt = 0;

	public function __construct() {
		$this->addType('channelId', 'integer');
		$this->addType('shareType', 'string');
		$this->addType('shareWith', 'string');
		$this->addType('role', 'string');
		$this->addType('createdAt', 'integer');
	}
}
