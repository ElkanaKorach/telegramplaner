<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int|null getPostId()
 * @method void setPostId(?int $postId)
 * @method int|null getChannelId()
 * @method void setChannelId(?int $channelId)
 * @method string|null getPostTitle()
 * @method void setPostTitle(?string $postTitle)
 * @method string|null getChannelName()
 * @method void setChannelName(?string $channelName)
 * @method int|null getOccurrence()
 * @method void setOccurrence(?int $occurrence)
 * @method int getSentAt()
 * @method void setSentAt(int $sentAt)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method int|null getMessageId()
 * @method void setMessageId(?int $messageId)
 * @method string|null getError()
 * @method void setError(?string $error)
 * @method string|null getActor()
 * @method void setActor(?string $actor)
 * @method string|null getDetail()
 * @method void setDetail(?string $detail)
 * @method string|null getContent()
 * @method void setContent(?string $content)
 * @method string|null getMediaName()
 * @method void setMediaName(?string $mediaName)
 * @method int|null getMediaFileId()
 * @method void setMediaFileId(?int $mediaFileId)
 * @method string|null getMediaOwner()
 * @method void setMediaOwner(?string $mediaOwner)
 * @method string|null getChatId()
 * @method void setChatId(?string $chatId)
 * @method string|null getMessageIds()
 * @method void setMessageIds(?string $messageIds)
 * @method string|null getKind()
 * @method void setKind(?string $kind)
 * @method string|null getTopics()
 * @method void setTopics(?string $topics)
 * @method bool|null getManual()
 * @method void setManual(bool $manual)
 */
class LogEntry extends Entity implements JsonSerializable {
	public const STATUS_OK = 'ok';
	public const STATUS_ERROR = 'error';
	public const STATUS_RETRY = 'retry';
	public const STATUS_SKIPPED = 'skipped';

	protected $userId = '';
	protected $postId = null;
	protected $channelId = null;
	protected $postTitle = null;
	protected $channelName = null;
	protected $occurrence = null;
	protected $sentAt = 0;
	protected $status = '';
	protected $messageId = null;
	protected $error = null;
	protected $manual = false;
	protected $actor = null;
	protected $detail = null;
	protected $content = null;
	protected $mediaName = null;
	protected $mediaFileId = null;
	protected $mediaOwner = null;
	protected $chatId = null;
	protected $messageIds = null;
	protected $kind = null;
	protected $topics = null;

	private array $extra = [];

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('postId', 'integer');
		$this->addType('channelId', 'integer');
		$this->addType('postTitle', 'string');
		$this->addType('channelName', 'string');
		$this->addType('occurrence', 'integer');
		$this->addType('sentAt', 'integer');
		$this->addType('status', 'string');
		$this->addType('messageId', 'integer');
		$this->addType('error', 'string');
		$this->addType('manual', 'boolean');
		$this->addType('actor', 'string');
		$this->addType('detail', 'string');
		$this->addType('content', 'string');
		$this->addType('mediaName', 'string');
		$this->addType('mediaFileId', 'integer');
		$this->addType('mediaOwner', 'string');
		$this->addType('chatId', 'string');
		$this->addType('messageIds', 'string');
		$this->addType('kind', 'string');
		$this->addType('topics', 'string');
	}

	public function setExtra(array $extra): void {
		$this->extra = $extra + $this->extra;
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'postId' => $this->postId,
			'channelId' => $this->channelId,
			'postTitle' => $this->postTitle,
			'channelName' => $this->channelName,
			'occurrence' => $this->occurrence,
			'sentAt' => $this->sentAt,
			'status' => $this->status,
			'messageId' => $this->messageId,
			'error' => $this->error,
			'manual' => (bool)$this->manual,
			'actor' => $this->actor,
			'detail' => $this->detail,
			'content' => $this->content,
			'mediaName' => $this->mediaName,
			'mediaFileId' => $this->mediaFileId,
			'chatId' => $this->chatId,
			'messageIds' => json_decode((string)$this->messageIds, true) ?: [],
			'kind' => $this->kind ?? 'message',
			'topics' => json_decode((string)$this->topics, true) ?: [],
		] + $this->extra;
	}
}
