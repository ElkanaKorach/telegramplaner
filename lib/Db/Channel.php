<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getName()
 * @method void setName(string $name)
 * @method string|null getBotToken()
 * @method void setBotToken(?string $botToken)
 * @method string getChatId()
 * @method void setChatId(string $chatId)
 * @method int|null getThreadId()
 * @method void setThreadId(?int $threadId)
 * @method string|null getChatTitle()
 * @method void setChatTitle(?string $chatTitle)
 * @method string|null getChatType()
 * @method void setChatType(?string $chatType)
 * @method string|null getBotUsername()
 * @method void setBotUsername(?string $botUsername)
 * @method bool|null getRequireApproval()
 * @method void setRequireApproval(bool $requireApproval)
 * @method string|null getLocationName()
 * @method void setLocationName(?string $locationName)
 * @method string|null getLatitude()
 * @method void setLatitude(?string $latitude)
 * @method string|null getLongitude()
 * @method void setLongitude(?string $longitude)
 * @method string|null getOptions()
 * @method void setOptions(?string $options)
 * @method string|null getState()
 * @method void setState(?string $state)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Channel extends Entity implements JsonSerializable {
	protected $userId = '';
	protected $name = '';
	protected $botToken = null;
	protected $chatId = '';
	protected $threadId = null;
	protected $chatTitle = null;
	protected $chatType = null;
	protected $botUsername = null;
	protected $requireApproval = false;
	protected $locationName = null;
	protected $latitude = null;
	protected $longitude = null;
	protected $options = null;
	protected $state = null;
	protected $createdAt = 0;
	protected $updatedAt = 0;

	/** Laufzeitdaten für die Ausgabe (Rolle, Team, Token-Hinweis), nie gespeichert. */
	private array $extra = [];

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('name', 'string');
		$this->addType('botToken', 'string');
		$this->addType('chatId', 'string');
		$this->addType('threadId', 'integer');
		$this->addType('chatTitle', 'string');
		$this->addType('chatType', 'string');
		$this->addType('botUsername', 'string');
		$this->addType('requireApproval', 'boolean');
		$this->addType('locationName', 'string');
		$this->addType('latitude', 'string');
		$this->addType('longitude', 'string');
		$this->addType('options', 'string');
		$this->addType('state', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function getOptionsArray(): array {
		$decoded = json_decode((string)$this->options, true);
		return is_array($decoded) ? $decoded : [];
	}

	public function option(string $key, mixed $default = null): mixed {
		return $this->getOptionsArray()[$key] ?? $default;
	}

	public function setOptionsArray(array $options): void {
		$options = array_filter($options, static fn ($v) => $v !== null);
		$this->setOptions($options === [] ? null : json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}

	public function getStateArray(): array {
		$decoded = json_decode((string)$this->state, true);
		return is_array($decoded) ? $decoded : [];
	}

	public function setExtra(array $extra): void {
		$this->extra = $extra + $this->extra;
	}

	public function getExtra(string $key, mixed $default = null): mixed {
		return $this->extra[$key] ?? $default;
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'name' => $this->name,
			'chatId' => $this->chatId,
			'threadId' => $this->threadId,
			'chatTitle' => $this->chatTitle,
			'chatType' => $this->chatType,
			'botUsername' => $this->botUsername,
			'hasToken' => $this->botToken !== null && $this->botToken !== '',
			'requireApproval' => (bool)$this->requireApproval,
			'location' => [
				'name' => $this->locationName ?? '',
				'latitude' => $this->latitude !== null && $this->latitude !== '' ? (float)$this->latitude : null,
				'longitude' => $this->longitude !== null && $this->longitude !== '' ? (float)$this->longitude : null,
			],
			'options' => (object)$this->getOptionsArray(),
			'health' => $this->getStateArray()['health'] ?? null,
			'indexMessageId' => $this->getStateArray()['indexMessageId'] ?? null,
			'ownerId' => $this->userId,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		] + $this->extra;
	}
}
