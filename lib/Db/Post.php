<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int|null getChannelId()
 * @method void setChannelId(?int $channelId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method string|null getContent()
 * @method void setContent(?string $content)
 * @method string getParseMode()
 * @method void setParseMode(string $parseMode)
 * @method string|null getMediaPath()
 * @method void setMediaPath(?string $mediaPath)
 * @method int|null getMediaFileId()
 * @method void setMediaFileId(?int $mediaFileId)
 * @method string getMediaType()
 * @method void setMediaType(string $mediaType)
 * @method bool|null getSilent()
 * @method void setSilent(bool $silent)
 * @method bool|null getProtect()
 * @method void setProtect(bool $protect)
 * @method bool|null getDisablePreview()
 * @method void setDisablePreview(bool $disablePreview)
 * @method bool|null getPin()
 * @method void setPin(bool $pin)
 * @method string|null getSchedule()
 * @method void setSchedule(?string $schedule)
 * @method bool|null getEnabled()
 * @method void setEnabled(bool $enabled)
 * @method int|null getNextRun()
 * @method void setNextRun(?int $nextRun)
 * @method int getRetryCount()
 * @method void setRetryCount(int $retryCount)
 * @method int|null getRetryOccurrence()
 * @method void setRetryOccurrence(?int $retryOccurrence)
 * @method int getRunCount()
 * @method void setRunCount(int $runCount)
 * @method int|null getLastRun()
 * @method void setLastRun(?int $lastRun)
 * @method string|null getLastStatus()
 * @method void setLastStatus(?string $lastStatus)
 * @method string|null getLastError()
 * @method void setLastError(?string $lastError)
 * @method string getApproval()
 * @method void setApproval(string $approval)
 * @method string|null getApprovedBy()
 * @method void setApprovedBy(?string $approvedBy)
 * @method int|null getApprovedAt()
 * @method void setApprovedAt(?int $approvedAt)
 * @method string|null getReviewNote()
 * @method void setReviewNote(?string $reviewNote)
 * @method string|null getMediaOwner()
 * @method void setMediaOwner(?string $mediaOwner)
 * @method string|null getUpdatedBy()
 * @method void setUpdatedBy(?string $updatedBy)
 * @method int|null getVerseCollectionId()
 * @method void setVerseCollectionId(?int $verseCollectionId)
 * @method string|null getVerseMode()
 * @method void setVerseMode(?string $verseMode)
 * @method int|null getPoolCollectionId()
 * @method void setPoolCollectionId(?int $poolCollectionId)
 * @method string|null getPoolMode()
 * @method void setPoolMode(?string $poolMode)
 * @method string|null getRotation()
 * @method void setRotation(?string $rotation)
 * @method string|null getOptions()
 * @method void setOptions(?string $options)
 * @method int|null getSeriesId()
 * @method void setSeriesId(?int $seriesId)
 * @method int|null getEventId()
 * @method void setEventId(?int $eventId)
 * @method int|null getFollowPostId()
 * @method void setFollowPostId(?int $followPostId)
 * @method int|null getApprovalStage()
 * @method void setApprovalStage(?int $approvalStage)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Post extends Entity implements JsonSerializable {
	protected $userId = '';
	protected $channelId = null;
	protected $title = '';
	protected $content = null;
	protected $parseMode = 'HTML';
	protected $mediaPath = null;
	protected $mediaFileId = null;
	protected $mediaType = 'auto';
	protected $silent = false;
	protected $protect = false;
	protected $disablePreview = false;
	protected $pin = false;
	protected $schedule = null;
	protected $enabled = true;
	protected $nextRun = null;
	protected $retryCount = 0;
	protected $retryOccurrence = null;
	protected $runCount = 0;
	protected $lastRun = null;
	protected $lastStatus = null;
	protected $lastError = null;
	protected $approval = 'approved';
	protected $approvedBy = null;
	protected $approvedAt = null;
	protected $reviewNote = null;
	protected $updatedBy = null;
	protected $mediaOwner = null;
	protected $verseCollectionId = null;
	protected $verseMode = null;
	protected $poolCollectionId = null;
	protected $poolMode = null;
	protected $rotation = null;
	protected $options = null;
	protected $seriesId = null;
	protected $eventId = null;
	protected $followPostId = null;
	protected $approvalStage = null;
	protected $createdAt = 0;
	protected $updatedAt = 0;

	public const APPROVED = 'approved';
	public const PENDING = 'pending';
	public const REJECTED = 'rejected';

	/** Laufzeitdaten für die Ausgabe, werden nicht gespeichert. */
	private string $scheduleSummary = '';
	private array $extra = [];

	public function __construct() {
		$this->addType('userId', 'string');
		$this->addType('channelId', 'integer');
		$this->addType('title', 'string');
		$this->addType('content', 'string');
		$this->addType('parseMode', 'string');
		$this->addType('mediaPath', 'string');
		$this->addType('mediaFileId', 'integer');
		$this->addType('mediaType', 'string');
		$this->addType('silent', 'boolean');
		$this->addType('protect', 'boolean');
		$this->addType('disablePreview', 'boolean');
		$this->addType('pin', 'boolean');
		$this->addType('schedule', 'string');
		$this->addType('enabled', 'boolean');
		$this->addType('nextRun', 'integer');
		$this->addType('retryCount', 'integer');
		$this->addType('retryOccurrence', 'integer');
		$this->addType('runCount', 'integer');
		$this->addType('lastRun', 'integer');
		$this->addType('lastStatus', 'string');
		$this->addType('lastError', 'string');
		$this->addType('approval', 'string');
		$this->addType('approvedBy', 'string');
		$this->addType('approvedAt', 'integer');
		$this->addType('reviewNote', 'string');
		$this->addType('updatedBy', 'string');
		$this->addType('mediaOwner', 'string');
		$this->addType('verseCollectionId', 'integer');
		$this->addType('verseMode', 'string');
		$this->addType('poolCollectionId', 'integer');
		$this->addType('poolMode', 'string');
		$this->addType('rotation', 'string');
		$this->addType('options', 'string');
		$this->addType('seriesId', 'integer');
		$this->addType('eventId', 'integer');
		$this->addType('followPostId', 'integer');
		$this->addType('approvalStage', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function getScheduleArray(): array {
		$decoded = json_decode((string)$this->schedule, true);
		return is_array($decoded) ? $decoded : [];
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
		ksort($options);
		$this->setOptions($options === [] ? null : json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}

	public function getRotationArray(): array {
		$decoded = json_decode((string)$this->rotation, true);
		return is_array($decoded) ? $decoded : [];
	}

	public function getScheduleSummary(): string {
		return $this->scheduleSummary;
	}

	public function setScheduleSummary(string $summary): void {
		$this->scheduleSummary = $summary;
	}

	public function setExtra(array $extra): void {
		$this->extra = $extra + $this->extra;
	}

	public function getState(): string {
		if (!$this->enabled) {
			if ($this->option('agentDraft')) {
				return $this->option('agentSubmitted') ? 'submitted' : 'draft';
			}
			return 'paused';
		}
		if ($this->nextRun === null) {
			// Folgeposts und Posts nach der Sichtung warten auf ihren Auslöser
			$type = $this->getScheduleArray()['type'] ?? '';
			return $type === 'follow' || $type === 'sighting' ? 'waiting' : 'done';
		}
		return $this->retryCount > 0 ? 'retry' : 'scheduled';
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'channelId' => $this->channelId,
			'title' => $this->title,
			'content' => $this->content ?? '',
			'parseMode' => $this->parseMode,
			'mediaPath' => $this->mediaPath,
			'mediaFileId' => $this->mediaFileId,
			'mediaType' => $this->mediaType,
			'silent' => (bool)$this->silent,
			'protect' => (bool)$this->protect,
			'disablePreview' => (bool)$this->disablePreview,
			'pin' => (bool)$this->pin,
			'schedule' => $this->getScheduleArray(),
			'scheduleSummary' => $this->scheduleSummary,
			'enabled' => (bool)$this->enabled,
			'state' => $this->getState(),
			'nextRun' => $this->nextRun,
			'retryCount' => $this->retryCount,
			'runCount' => $this->runCount,
			'lastRun' => $this->lastRun,
			'lastStatus' => $this->lastStatus,
			'lastError' => $this->lastError,
			'approval' => $this->approval,
			'approvedBy' => $this->approvedBy,
			'approvedAt' => $this->approvedAt,
			'reviewNote' => $this->reviewNote,
			'authorId' => $this->userId,
			'updatedBy' => $this->updatedBy,
			'mediaOwner' => $this->mediaOwner ?? $this->userId,
			'verseCollectionId' => $this->verseCollectionId,
			'verseMode' => $this->verseMode ?? 'day',
			'poolCollectionId' => $this->poolCollectionId,
			'poolMode' => $this->poolMode ?? 'shuffle',
			'options' => (object)$this->getOptionsArray(),
			'seriesId' => $this->seriesId,
			'eventId' => $this->eventId,
			'approvalStage' => $this->approvalStage,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
		] + $this->extra;
	}
}
