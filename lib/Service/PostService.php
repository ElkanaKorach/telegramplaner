<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\Collection;
use OCA\TelegramPlaner\Db\CollectionMapper;
use OCA\TelegramPlaner\Db\LogEntry;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Schedule\CivilDate;
use OCA\TelegramPlaner\Schedule\CrescentVisibility;
use OCA\TelegramPlaner\Schedule\InvalidScheduleException;
use OCA\TelegramPlaner\Schedule\MoonPhases;
use OCA\TelegramPlaner\Schedule\ScheduleEngine;
use OCA\TelegramPlaner\Schedule\SunTimes;
use OCA\TelegramPlaner\Telegram\TelegramException;
use OCA\TelegramPlaner\Telegram\TelegramHtml;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Log\LoggerInterface;

/**
 * Posts gehören zu einem Kanal. Wer den Kanal sehen darf, sieht auch dessen Posts;
 * was jemand ändern darf, regelt die Rolle im Team (siehe AccessService).
 */
class PostService {
	/** Felder, deren Änderung bei Freigabepflicht eine neue Freigabe verlangt. */
	private const REVIEWED_FIELDS = ['channelId', 'content', 'parseMode', 'mediaPath', 'mediaFileId', 'mediaType',
		'silent', 'protect', 'disablePreview', 'pin', 'schedule', 'verseCollectionId', 'verseMode', 'poolCollectionId', 'poolMode',
		'options', 'seriesId'];
	/** Optionen, die nur die App selbst setzt */
	private const SYSTEM_OPTIONS = ['repostOf', 'eventStage', 'agent', 'agentDraft', 'agentSubmitted'];
	/** Kennzeichen eines Agenten-Entwurfs; fallen weg, sobald der Post aktiv ist */
	private const DRAFT_OPTIONS = ['agentDraft', 'agentSubmitted'];

	public function __construct(
		private PostMapper $mapper,
		private LogEntryMapper $logMapper,
		private ChannelService $channels,
		private AccessService $access,
		private MediaService $media,
		private SenderService $sender,
		private SettingsService $settings,
		private LocationResolver $locations,
		private NotificationService $notifications,
		private ScheduleEngine $engine,
		private LoggerInterface $logger,
		private CollectionMapper $collections,
		private BlockService $blocks,
		private AfterSendService $afterSend,
		private ApprovalService $approvals,
		private VersionService $versions,
		private SeriesService $series,
		private ActionService $actions,
		private AgentContext $agentContext,
	) {
	}

	/**
	 * @return Post[]
	 */
	public function list(string $userId): array {
		$posts = $this->mapper->findByChannels($this->access->channelIds($userId));
		return array_map(fn (Post $p) => $this->decorate($p, $userId), $posts);
	}

	/**
	 * @throws NotFoundException
	 */
	public function get(int $id, string $userId): Post {
		return $this->decorate($this->load($id, $userId), $userId);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function create(string $userId, array $data): Post {
		$post = new Post();
		$post->setUserId($userId);
		$post->setCreatedAt(time());
		$this->apply($post, $data, true, $userId);
		$post->setUpdatedAt(time());
		$post = $this->mapper->insert($post);
		$this->afterSave($post, $userId);
		return $this->decorate($post, $userId);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function update(int $id, string $userId, array $data): Post {
		$post = $this->load($id, $userId);
		if (isset($data['baseUpdatedAt']) && empty($data['force']) && (int)$data['baseUpdatedAt'] !== (int)$post->getUpdatedAt()) {
			throw new ConflictException(sprintf(
				'%s hat diesen Post inzwischen geändert (%s). Bitte neu laden oder deine Fassung bewusst speichern.',
				$this->access->displayName($post->getUpdatedBy() ?? $post->getUserId()),
				date('d.m.Y H:i', (int)$post->getUpdatedAt()),
			));
		}
		if (!$this->permissions($post, $userId)['edit']) {
			throw new ValidationException('Du darfst diesen Post nicht ändern.');
		}
		$this->versions->snapshot($post);
		$previous = (int)$post->getUpdatedAt();
		$this->apply($post, $data, false, $userId);
		// strikt steigend, damit gleichzeitige Änderungen in derselben Sekunde erkannt werden
		$post->setUpdatedAt(max(time(), $previous + 1));
		$post = $this->mapper->update($post);
		$this->afterSave($post, $userId);
		return $this->decorate($post, $userId);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function delete(int $id, string $userId): void {
		$post = $this->load($id, $userId);
		if (!$this->permissions($post, $userId)['delete']) {
			throw new ValidationException('Posts anderer Personen dürfen nur Personen mit Freigaberecht löschen.');
		}
		$this->notifications->dismiss('approval_requested', $post);
		$this->versions->trash($post, $userId);
		$this->actions->cancelForPost((int)$post->getId());
		$this->mapper->delete($post);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function duplicate(int $id, string $userId): Post {
		$source = $this->load($id, $userId);
		$copy = new Post();
		$copy->setUserId($userId);
		$copy->setChannelId($source->getChannelId());
		$copy->setTitle(mb_substr($source->getTitle() . ' (Kopie)', 0, 255));
		$copy->setContent($source->getContent());
		$copy->setParseMode($source->getParseMode());
		$copy->setMediaPath($source->getMediaPath());
		$copy->setMediaFileId($source->getMediaFileId());
		$copy->setMediaOwner($source->getMediaOwner() ?? $source->getUserId());
		$copy->setMediaType($source->getMediaType());
		$copy->setSilent((bool)$source->getSilent());
		$copy->setProtect((bool)$source->getProtect());
		$copy->setDisablePreview((bool)$source->getDisablePreview());
		$copy->setPin((bool)$source->getPin());
		$copy->setOptionsArray(array_diff_key($source->getOptionsArray(), array_flip(self::SYSTEM_OPTIONS)));
		$copy->setSeriesId($source->getSeriesId());
		$copy->setFollowPostId($source->getFollowPostId());
		$copy->setVerseCollectionId($source->getVerseCollectionId());
		$copy->setVerseMode($source->getVerseMode());
		$copy->setPoolCollectionId($source->getPoolCollectionId());
		$copy->setPoolMode($source->getPoolMode());
		$copy->setSchedule($source->getSchedule());
		$copy->setEnabled(false);
		$copy->setUpdatedBy($userId);
		$this->applyApproval($copy, $this->channelOf($copy), $userId, true);
		$copy->setNextRun($this->safeNext($copy, time()));
		$copy->setCreatedAt(time());
		$copy->setUpdatedAt(time());
		$copy = $this->mapper->insert($copy);
		$this->afterSave($copy, $userId);
		return $this->decorate($copy, $userId);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function setEnabled(int $id, string $userId, bool $enabled): Post {
		$post = $this->load($id, $userId);
		if ($enabled && !ScheduleEngine::isTriggered($post->getScheduleArray())) {
			$next = $this->computeNext($post, time());
			if ($next === null) {
				throw new ValidationException('Für diesen Zeitplan gibt es keinen Termin in der Zukunft. Bitte den Zeitplan anpassen.');
			}
			$post->setNextRun($next);
			$post->setRetryCount(0);
			$post->setRetryOccurrence(null);
		}
		$post->setEnabled($enabled);
		if ($enabled) {
			$this->clearDraftMarks($post);
		}
		$post->setUpdatedBy($userId);
		$post->setUpdatedAt(time());
		return $this->decorate($this->mapper->update($post), $userId);
	}

	/**
	 * Optionen setzen, die nur die App selbst vergibt (z. B. Herkunft von einem Agenten). null entfernt.
	 *
	 * @throws NotFoundException
	 */
	public function setSystemOptions(int $id, array $values): Post {
		try {
			$post = $this->mapper->findById($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Post nicht gefunden.');
		}
		$options = $post->getOptionsArray();
		foreach ($values as $k => $v) {
			if (!in_array($k, self::SYSTEM_OPTIONS, true)) {
				continue;
			}
			if ($v === null) {
				unset($options[$k]);
			} else {
				$options[$k] = $v;
			}
		}
		$post->setOptionsArray($options);
		return $this->mapper->update($post);
	}

	private function clearDraftMarks(Post $post): void {
		$options = $post->getOptionsArray();
		if (array_intersect_key($options, array_flip(self::DRAFT_OPTIONS)) !== []) {
			$post->setOptionsArray(array_diff_key($options, array_flip(self::DRAFT_OPTIONS)));
		}
	}

	/**
	 * Freigeben (bei mehreren Stufen: die aktuelle Stufe).
	 *
	 * @throws ValidationException|NotFoundException
	 */
	public function approve(int $id, string $userId): Post {
		$post = $this->load($id, $userId);
		$channel = $this->channelOf($post);
		if ($post->getApproval() !== Post::PENDING) {
			if ($post->getApproval() === Post::REJECTED && AccessService::atLeast($this->access->roleFor($channel, $userId), AccessService::MODERATOR)) {
				// „Doch freigeben“ nach einer Ablehnung: von vorn durch die Stufen
				$post->setApproval(Post::PENDING);
				$post->setApprovalStage(0);
				$this->approvals->clear((int)$post->getId());
			} else {
				throw new ValidationException('Dieser Post wartet nicht auf eine Freigabe.');
			}
		}
		if (!$this->approvals->canApprove($post, $channel, $userId)) {
			throw new ValidationException('Diese Freigabestufe („' . $this->approvals->stageName($channel, $this->approvals->currentStage($post)) . '“) gibst du nicht frei.');
		}
		$stageName = $this->approvals->stageName($channel, $this->approvals->currentStage($post));
		$done = $this->approvals->approveStage($post, $channel, $userId);
		$post->setUpdatedAt(time());
		$post = $this->mapper->update($post);
		$this->notifications->dismiss('approval_requested', $post);
		$by = $this->access->displayName($userId);
		if ($done) {
			$this->notifications->notify([$post->getUserId(), (string)$post->getUpdatedBy()], 'approved', ['by' => $by], $post, $userId);
		} else {
			$next = $this->approvals->currentStage($post);
			$this->notifications->notify([$post->getUserId(), (string)$post->getUpdatedBy()], 'approved_stage', [
				'by' => $by, 'stage' => $stageName, 'next' => $this->approvals->stageName($channel, $next),
			], $post, $userId);
			$this->notifications->notify($this->approvals->stageMembers($channel, $next), 'approval_requested', [
				'by' => $by, 'channel' => $channel->getName(), 'stage' => $this->approvals->stageName($channel, $next),
			], $post, $userId);
		}
		return $this->decorate($post, $userId);
	}

	/**
	 * Ablehnen mit Begründung: der Post wird nicht gesendet, bis er geändert und freigegeben ist.
	 *
	 * @throws ValidationException|NotFoundException
	 */
	public function reject(int $id, string $userId, string $note): Post {
		$post = $this->load($id, $userId);
		$channel = $this->channelOf($post);
		if (!$this->approvals->canApprove($post, $channel, $userId)
			&& !($post->getApproval() === Post::APPROVED && AccessService::atLeast($this->access->roleFor($channel, $userId), AccessService::MODERATOR) && $channel->getRequireApproval())) {
			throw new ValidationException('Ablehnen darf nur, wer die aktuelle Freigabestufe freigibt.');
		}
		$note = trim($note);
		if ($note === '') {
			throw new ValidationException('Bitte kurz begründen, was geändert werden soll.');
		}
		$post->setApproval(Post::REJECTED);
		$post->setApprovalStage(null);
		$post->setApprovedBy($userId);
		$post->setApprovedAt(time());
		$post->setReviewNote(mb_substr($note, 0, 2000));
		$post->setUpdatedAt(time());
		$post = $this->mapper->update($post);
		$this->approvals->clear((int)$post->getId());
		$this->notifications->dismiss('approval_requested', $post);
		$this->notifications->notify([$post->getUserId(), (string)$post->getUpdatedBy()], 'rejected', [
			'by' => $this->access->displayName($userId),
			'note' => mb_substr($note, 0, 500),
		], $post, $userId);
		return $this->decorate($post, $userId);
	}

	/**
	 * Sofort senden, ohne den Zeitplan zu verändern.
	 *
	 * @throws ValidationException|NotFoundException
	 */
	public function sendNow(int $id, string $userId): array {
		$post = $this->load($id, $userId);
		if (!$this->permissions($post, $userId)['send']) {
			throw new ValidationException('In diesem Kanal dürfen nur Personen mit Freigaberecht sofort senden.');
		}
		$now = time();
		try {
			$result = $this->sender->send($post, $now, $post->getRunCount() + 1);
		} catch (TelegramException|ValidationException|NotFoundException $e) {
			$log = new LogEntry();
			$log->setUserId($post->getUserId());
			$log->setPostId($post->getId());
			$log->setChannelId($post->getChannelId());
			$log->setPostTitle($post->getTitle());
			$log->setOccurrence($now);
			$log->setSentAt($now);
			$log->setManual(true);
			$log->setActor($userId);
			$log->setStatus(LogEntry::STATUS_ERROR);
			$log->setError($e->getMessage());
			$this->logMapper->insert($log);
			throw new ValidationException($e->getMessage());
		}
		$this->afterSend->success($post, $now, $result, true, $userId);
		// Auch von Hand Gesendetes zählt für „ohne Wiederholung“ und „der Reihe nach“
		if ($result['rotation'] !== []) {
			$this->mapper->updateRotation($post->getId(), json_encode($result['rotation']));
		}
		return ['messageId' => $result['messageId'], 'note' => $result['note'], 'detail' => $result['detail']];
	}

	/**
	 * Vorschau für einen (noch nicht gespeicherten) Zeitplan.
	 *
	 * @throws ValidationException
	 */
	public function previewSchedule(string $userId, array $input, int $count = 10, int $runCount = 0, ?int $channelId = null): array {
		$location = $this->previewLocation($userId, $channelId);
		try {
			$schedule = $this->engine->normalize($input, $this->settings->getUserTimezone($userId), time(), $location);
			$remaining = isset($schedule['maxRuns']) && $schedule['maxRuns'] !== null ? $schedule['maxRuns'] - $runCount : null;
			$occurrences = ScheduleEngine::isTriggered($schedule) ? [] : $this->engine->upcoming($schedule, time(), $count, $location, $remaining);
		} catch (InvalidScheduleException $e) {
			throw new ValidationException($e->getMessage());
		}
		$summary = $this->engine->summary($schedule);
		if ($schedule['type'] === 'follow') {
			$delay = (int)($schedule['delayMinutes'] ?? 0);
			$summary = 'Wähle den Post, nach dem dieser gesendet wird.';
			if (!empty($schedule['afterPostId'])) {
				try {
					$leader = $this->load((int)$schedule['afterPostId'], $userId);
					$summary = ($delay === 0 ? 'Direkt' : ScheduleEngine::duration($delay)) . ' nach „' . $leader->getTitle() . '“';
					$occurrences = array_slice(array_map(static fn ($ts) => $ts + $delay * 60, $this->occurrences($leader, time() - $delay * 60, time() + 400 * 86400)), 0, $count);
					if (!$leader->getEnabled()) {
						$summary .= ' (dieser Post ist pausiert)';
					}
				} catch (NotFoundException) {
					$summary = 'Der gewählte Post wurde nicht gefunden.';
				}
			}
		}
		if ($schedule['type'] === 'sighting' && $location !== null) {
			// Voraussichtliche Termine nach der Sichel-Prognose; gesendet wird erst nach der Bestätigung
			$tz = new \DateTimeZone($schedule['timezone']);
			$occurrences = [];
			$k = MoonPhases::lunationAt(time() - 3 * 86400);
			for ($i = 0; count($occurrences) < min($count, 4) && $i < 8; $i++) {
				$conj = MoonPhases::phaseTimestamp($k + $i, MoonPhases::NEW);
				$first = CrescentVisibility::firstEvening($conj, $location->latitude, $location->longitude, $tz);
				$ts = $this->engine->sightingTime($schedule, $first['days'], $location, (int)($first['evening']['sunset'] ?? $conj) + 1800);
				if ($ts > time()) {
					$occurrences[] = $ts;
				}
			}
			$summary .= ' – voraussichtlich (nach der Prognose)';
		}
		$sun = null;
		if ($location !== null) {
			$today = CivilDate::daysOf(time(), new \DateTimeZone($schedule['timezone']));
			$sun = [
				'sunrise' => SunTimes::event($today, $location->latitude, $location->longitude, SunTimes::SUNRISE),
				'sunset' => SunTimes::event($today, $location->latitude, $location->longitude, SunTimes::SUNSET),
			];
		}
		return [
			'schedule' => $schedule,
			'summary' => $summary,
			'occurrences' => $occurrences,
			'timezone' => $schedule['timezone'],
			'location' => $location === null ? null : [
				'name' => $location->name,
				'latitude' => $location->latitude,
				'longitude' => $location->longitude,
			],
			'sun' => $sun,
		];
	}

	/**
	 * Text wie beim Senden aufbereiten, mit Vers und Zufallseintrag für den nächsten Termin.
	 *
	 * @param array{postId?:?int,verseCollectionId?:?int,verseMode?:?string,poolCollectionId?:?int,poolMode?:?string} $blocks
	 */
	public function previewText(string $userId, string $content, string $parseMode, ?array $scheduleInput, int $runCount = 0, ?int $channelId = null, array $blocks = []): array {
		if ($channelId !== null && !isset($this->access->rolesFor($userId)[$channelId])) {
			$channelId = null;
		}
		$post = new Post();
		$post->setUserId($userId);
		$post->setChannelId($channelId);
		$post->setContent($content);
		$post->setParseMode($parseMode === 'plain' ? 'plain' : 'HTML');
		// Bisheriger Stand der Reihenfolge, damit „der Reihe nach“ den richtigen Eintrag zeigt
		if (!empty($blocks['postId'])) {
			try {
				$post->setRotation($this->load((int)$blocks['postId'], $userId)->getRotation());
			} catch (NotFoundException) {
				// neuer oder fremder Post: ohne Stand
			}
		}
		$post->setVerseCollectionId(isset($blocks['verseCollectionId']) && $blocks['verseCollectionId'] !== '' ? (int)$blocks['verseCollectionId'] : null);
		$post->setVerseMode(isset($blocks['verseMode']) ? (string)$blocks['verseMode'] : null);
		$post->setPoolCollectionId(isset($blocks['poolCollectionId']) && $blocks['poolCollectionId'] !== '' ? (int)$blocks['poolCollectionId'] : null);
		$post->setPoolMode(isset($blocks['poolMode']) ? (string)$blocks['poolMode'] : null);
		$occurrence = time();
		$timezone = $this->settings->getUserTimezone($userId);
		$post->setSchedule(json_encode(['timezone' => $timezone]));
		if ($scheduleInput !== null) {
			try {
				$location = $this->locations->forPost($post);
				$schedule = $this->engine->normalize($scheduleInput, $timezone, time(), $location);
				$post->setSchedule(json_encode($schedule));
				$occurrence = $this->engine->next($schedule, time(), $location) ?? time();
			} catch (InvalidScheduleException) {
				// Vorschau mit dem aktuellen Zeitpunkt
			}
		}
		$sel = $this->sender->selectBlocks($post, $occurrence, true);
		$rendered = $this->sender->renderText($post, $occurrence, $runCount + 1, $sel);
		return [
			'html' => $post->getParseMode() === 'HTML' ? $rendered : TelegramHtml::escape($rendered),
			'length' => $rendered === '' ? 0 : $this->sender->textLength($post, $rendered),
			'occurrence' => $occurrence,
			'blocks' => $this->blocks->describe($sel),
		];
	}

	/**
	 * Post aus einem (noch nicht gespeicherten) Formular für Vorschau und Prüfung.
	 */
	public function transient(string $userId, array $data): Post {
		$post = new Post();
		$post->setUserId($userId);
		$existing = null;
		if (!empty($data['postId'])) {
			try {
				$existing = $this->load((int)$data['postId'], $userId);
				$post->setId($existing->getId());
				$post->setUserId($existing->getUserId());
				$post->setRotation($existing->getRotation());
				$post->setRunCount($existing->getRunCount());
				$post->setLastRun($existing->getLastRun());
				$post->setNextRun($existing->getNextRun());
				$post->setUpdatedAt($existing->getUpdatedAt());
				$post->setApproval($existing->getApproval());
				$post->setTitle($existing->getTitle());
			} catch (NotFoundException) {
				$existing = null;
			}
		}
		$channelId = isset($data['channelId']) && $data['channelId'] !== '' ? (int)$data['channelId'] : null;
		if ($channelId !== null && isset($this->access->rolesFor($userId)[$channelId])) {
			$post->setChannelId($channelId);
		}
		if (isset($data['title'])) {
			$post->setTitle((string)$data['title']);
		}
		$post->setContent(str_replace(["\r\n", "\r"], "\n", (string)($data['content'] ?? '')));
		$post->setParseMode(($data['parseMode'] ?? 'HTML') === 'plain' ? 'plain' : 'HTML');
		$fileId = isset($data['mediaFileId']) && $data['mediaFileId'] !== '' ? (int)$data['mediaFileId'] : null;
		$path = isset($data['mediaPath']) && $data['mediaPath'] !== '' ? (string)$data['mediaPath'] : null;
		if ($fileId !== null || $path !== null) {
			$post->setMediaFileId($fileId);
			$post->setMediaPath($path);
			$post->setMediaOwner($existing !== null && $existing->getMediaFileId() === $fileId ? ($existing->getMediaOwner() ?? $existing->getUserId()) : $userId);
			$post->setMediaType((string)($data['mediaType'] ?? 'auto'));
		}
		foreach (['silent', 'protect', 'disablePreview', 'pin'] as $flag) {
			$post->{'set' . ucfirst($flag)}((bool)($data[$flag] ?? false));
		}
		$post->setVerseCollectionId(!empty($data['verseCollectionId']) ? (int)$data['verseCollectionId'] : null);
		$post->setVerseMode(isset($data['verseMode']) ? (string)$data['verseMode'] : null);
		$post->setPoolCollectionId(!empty($data['poolCollectionId']) ? (int)$data['poolCollectionId'] : null);
		$post->setPoolMode(isset($data['poolMode']) ? (string)$data['poolMode'] : null);
		try {
			$post->setOptionsArray($this->normalizeOptions(is_array($data['options'] ?? null) ? $data['options'] : []));
		} catch (ValidationException) {
			$opts = is_array($data['options'] ?? null) ? $data['options'] : [];
			unset($opts['poll'], $opts['buttons']);
			$opts['kind'] = null;
			try {
				$post->setOptionsArray($this->normalizeOptions($opts));
			} catch (ValidationException) {
			}
		}
		$post->setSeriesId(!empty($data['seriesId']) ? (int)$data['seriesId'] : null);
		$post->setEventId(!empty($data['eventId']) ? (int)$data['eventId'] : ($existing?->getEventId()));
		$post->setEnabled(true);
		$timezone = $this->settings->getUserTimezone($userId);
		$post->setSchedule(json_encode(['timezone' => $timezone]));
		if (is_array($data['schedule'] ?? null)) {
			try {
				$schedule = $this->engine->normalize($data['schedule'], $timezone, time(), $this->locations->forPost($post));
				$post->setSchedule(json_encode($schedule));
			} catch (InvalidScheduleException) {
			}
		}
		return $post;
	}

	/**
	 * Nächster Termin eines (ungespeicherten) Posts für die Vorschau.
	 */
	public function previewOccurrence(Post $post): int {
		$schedule = $post->getScheduleArray();
		try {
			if (($schedule['type'] ?? '') === 'follow') {
				$leader = $this->mapper->findById((int)$schedule['afterPostId']);
				$list = $this->occurrences($leader, time(), time() + 400 * 86400);
				return isset($list[0]) ? $list[0] + (int)($schedule['delayMinutes'] ?? 0) * 60 : time();
			}
			return $this->engine->next($schedule, time(), $this->locations->forPost($post)) ?? time();
		} catch (\Throwable) {
			return time();
		}
	}

	/**
	 * Vorschau eines Formulars: Text, Knöpfe, Bausteine.
	 */
	public function previewDraft(string $userId, array $data): array {
		$post = $this->transient($userId, $data);
		$occurrence = $this->previewOccurrence($post);
		$sel = $this->sender->selectBlocks($post, $occurrence, true);
		$rendered = $this->sender->renderText($post, $occurrence, (int)($data['runCount'] ?? $post->getRunCount()) + 1, $sel, $occurrence);
		$channel = null;
		try {
			$channel = $post->getChannelId() !== null ? $this->channels->getById($post->getChannelId()) : null;
		} catch (NotFoundException) {
		}
		$poll = $post->option('kind') === 'poll' ? $post->option('poll') : null;
		if ($poll !== null) {
			$probe = clone $post;
			$probe->setOptionsArray(array_merge($post->getOptionsArray(), ['footer' => false]));
			$rendered = $this->sender->renderText($probe, $occurrence, $post->getRunCount() + 1, $sel, $occurrence);
		}
		return [
			'html' => $post->getParseMode() === 'HTML' ? $rendered : TelegramHtml::escape($rendered),
			'length' => $rendered === '' ? 0 : $this->sender->textLength($post, $rendered),
			'occurrence' => $occurrence,
			'blocks' => $this->blocks->describe($sel),
			'buttons' => $this->sender->replyMarkup($post, $channel)['inline_keyboard'] ?? [],
			'verseImage' => $this->sender->verseImageEnabled($post) && $sel->verse !== null,
			'poll' => $poll === null ? null : [
				'question' => mb_substr(TextTools::plain($rendered), 0, 300),
				'options' => $poll['options'],
				'quiz' => $poll['quiz'],
				'correct' => $poll['correct'],
				'multiple' => $poll['multiple'],
			],
		];
	}

	/**
	 * Alle Termine aller aktiven Posts in den Kanälen des Benutzers.
	 */
	public function upcoming(string $userId, int $days): array {
		$days = max(1, min(366, $days));
		$until = time() + $days * 86400;
		$channelNames = [];
		$approvalChannels = [];
		foreach ($this->channels->list($userId) as $channel) {
			$channelNames[$channel->getId()] = $channel->getName();
			if ($channel->getRequireApproval()) {
				$approvalChannels[$channel->getId()] = true;
			}
		}
		$items = [];
		foreach ($this->mapper->findByChannels(array_keys($channelNames)) as $post) {
			if (!$post->getEnabled()) {
				continue;
			}
			$approval = isset($approvalChannels[$post->getChannelId()]) ? $post->getApproval() : Post::APPROVED;
			foreach ($this->occurrences($post, time() - 60, $until) as $ts) {
				$items[] = [
					'postId' => $post->getId(),
					'title' => $post->getTitle(),
					'channelId' => $post->getChannelId(),
					'channelName' => $channelNames[$post->getChannelId()] ?? '',
					'authorName' => $this->access->displayName($post->getUserId()),
					'timestamp' => $ts,
					'hasMedia' => $post->getMediaPath() !== null && $post->getMediaPath() !== '',
					'retry' => $ts === $post->getNextRun() && $post->getRetryCount() > 0,
					'approval' => $approval,
				];
			}
		}
		usort($items, static fn ($a, $b) => $a['timestamp'] <=> $b['timestamp']);

		$timezone = $this->settings->getUserTimezone($userId);
		$tz = new \DateTimeZone($timezone);
		$now = time();
		$moon = [];
		foreach (MoonPhases::PHASES as $phase) {
			foreach (MoonPhases::between($phase, $now, $until) as $ts) {
				$moon[] = ['phase' => $phase, 'timestamp' => $ts];
			}
		}
		usort($moon, static fn ($a, $b) => $a['timestamp'] <=> $b['timestamp']);

		// Sonnenuntergang für Tage mit Posts (am Ort des jeweiligen Kanals bzw. des Benutzers)
		$location = $this->settings->getUserLocation($userId);
		$sun = [];
		foreach ($items as $item) {
			$days = CivilDate::daysOf($item['timestamp'], $tz);
			$key = CivilDate::format($days);
			$loc = $this->locations->forChannel($item['channelId'], $userId) ?? $location;
			if ($loc !== null && !isset($sun[$key])) {
				$sun[$key] = [
					'sunrise' => SunTimes::event($days, $loc->latitude, $loc->longitude, SunTimes::SUNRISE),
					'sunset' => SunTimes::event($days, $loc->latitude, $loc->longitude, SunTimes::SUNSET),
				];
			}
		}

		return [
			'items' => $items,
			'moon' => $moon,
			'sun' => $sun === [] ? new \stdClass() : $sun,
			'timezone' => $timezone,
			'from' => $now,
			'until' => $until,
		];
	}

	/**
	 * Nächster Termin unter Beachtung der Höchstzahl.
	 *
	 * @throws InvalidScheduleException
	 */
	public function computeNext(Post $post, int $after, int $extraRuns = 0): ?int {
		$schedule = $post->getScheduleArray();
		if ($schedule === []) {
			return null;
		}
		$maxRuns = $schedule['maxRuns'] ?? null;
		if ($maxRuns !== null && $post->getRunCount() + $extraRuns >= (int)$maxRuns) {
			return null;
		}
		return $this->engine->next($schedule, $after, $this->locations->forPost($post));
	}

	public function safeNext(Post $post, int $after, int $extraRuns = 0): ?int {
		try {
			return $this->computeNext($post, $after, $extraRuns);
		} catch (InvalidScheduleException $e) {
			$this->logger->warning('Telegram-Planer: Termin für Post ' . $post->getId() . ' nicht berechenbar: ' . $e->getMessage(), ['app' => 'telegramplaner']);
			return null;
		}
	}

	/**
	 * Darf der Post zu seinem Termin gesendet werden?
	 */
	public function isCleared(Post $post, Channel $channel): bool {
		return !$channel->getRequireApproval() || $post->getApproval() === Post::APPROVED;
	}

	/**
	 * Was darf der Benutzer mit diesem Post?
	 *
	 * @return array{edit:bool,delete:bool,send:bool,approve:bool}
	 */
	public function permissions(Post $post, string $userId): array {
		try {
			$channel = $this->channelOf($post);
		} catch (NotFoundException) {
			return ['edit' => false, 'delete' => false, 'send' => false, 'approve' => false];
		}
		$role = $this->access->roleFor($channel, $userId);
		$moderator = AccessService::atLeast($role, AccessService::MODERATOR);
		$editor = AccessService::atLeast($role, AccessService::EDITOR);
		return [
			'edit' => $editor,
			'delete' => $moderator || ($editor && $post->getUserId() === $userId),
			'send' => $channel->getRequireApproval() ? $moderator : $editor,
			'approve' => $this->approvals->canApprove($post, $channel, $userId)
				|| ($moderator && (bool)$channel->getRequireApproval() && $post->getApproval() === Post::REJECTED),
		];
	}

	public function decorate(Post $post, ?string $userId = null): Post {
		$schedule = $post->getScheduleArray();
		$summary = $schedule === [] ? '' : $this->engine->summary($schedule);
		if (($schedule['type'] ?? '') === 'follow') {
			try {
				$leader = $this->mapper->findById((int)$schedule['afterPostId']);
				$delay = (int)($schedule['delayMinutes'] ?? 0);
				$summary = ($delay === 0 ? 'Direkt' : ScheduleEngine::duration($delay)) . ' nach „' . $leader->getTitle() . '“';
			} catch (DoesNotExistException) {
				$summary = 'Nach einem gelöschten Post – wird nicht mehr gesendet';
			}
		}
		$post->setScheduleSummary($summary);
		$extra = [
			'authorName' => $this->access->displayName($post->getUserId()),
			'updatedByName' => $this->access->displayName($post->getUpdatedBy()),
			'approvedByName' => $this->access->displayName($post->getApprovedBy()),
		];
		if ($userId !== null) {
			$extra['permissions'] = $this->permissions($post, $userId);
		}
		try {
			$channel = $this->channelOf($post);
			if ($channel->getRequireApproval()) {
				$stage = $this->approvals->currentStage($post);
				$extra['approvalStages'] = $this->approvals->stageCount($channel);
				$extra['approvalStageName'] = $post->getApproval() === Post::PENDING ? $this->approvals->stageName($channel, $stage) : null;
			}
		} catch (NotFoundException) {
		}
		$post->setExtra($extra);
		return $post;
	}

	/**
	 * Post laden, wenn der Benutzer Zugriff auf seinen Kanal hat.
	 *
	 * @throws NotFoundException
	 */
	private function load(int $id, string $userId): Post {
		try {
			$post = $this->mapper->findById($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Post nicht gefunden.');
		}
		$channelId = $post->getChannelId();
		if ($channelId === null || !isset($this->access->rolesFor($userId)[$channelId])) {
			throw new NotFoundException('Post nicht gefunden.');
		}
		return $post;
	}

	/**
	 * @throws NotFoundException
	 */
	private function channelOf(Post $post): Channel {
		if ($post->getChannelId() === null) {
			throw new NotFoundException('Dem Post ist kein Kanal zugeordnet.');
		}
		return $this->channels->getById($post->getChannelId());
	}

	/**
	 * Folgepost: der vorherige Post muss sichtbar sein und darf keine Schleife bilden.
	 *
	 * @throws ValidationException
	 */
	private function checkFollow(Post $post, int $leaderId, string $userId): void {
		if ($post->getId() !== null && $leaderId === $post->getId()) {
			throw new ValidationException('Ein Post kann nicht auf sich selbst folgen.');
		}
		try {
			$leader = $this->load($leaderId, $userId);
		} catch (NotFoundException) {
			throw new ValidationException('Der Post, nach dem gesendet werden soll, wurde nicht gefunden.');
		}
		$seen = [];
		while (($leader->getScheduleArray()['type'] ?? '') === 'follow') {
			$next = (int)($leader->getScheduleArray()['afterPostId'] ?? 0);
			if ($post->getId() !== null && $next === $post->getId() || isset($seen[$next]) || count($seen) > 10) {
				throw new ValidationException('Folgeposts dürfen keine Schleife bilden.');
			}
			$seen[$next] = true;
			try {
				$leader = $this->mapper->findById($next);
			} catch (DoesNotExistException) {
				break;
			}
		}
	}

	/**
	 * Optionen prüfen und auf erlaubte Werte begrenzen.
	 *
	 * @throws ValidationException
	 */
	private function normalizeOptions(array $in): array {
		$out = [];
		if (($in['kind'] ?? '') === 'poll') {
			$p = is_array($in['poll'] ?? null) ? $in['poll'] : [];
			$options = array_values(array_filter(array_map(static fn ($o) => mb_substr(trim((string)$o), 0, 100), (array)($p['options'] ?? [])), static fn ($o) => $o !== ''));
			if (count($options) < 2 || count($options) > 10) {
				throw new ValidationException('Eine Umfrage braucht 2 bis 10 Antworten.');
			}
			$quiz = !empty($p['quiz']);
			$out['kind'] = 'poll';
			$out['poll'] = [
				'options' => $options,
				'multiple' => !$quiz && !empty($p['multiple']),
				'quiz' => $quiz,
				'correct' => $quiz ? max(0, min(count($options) - 1, (int)($p['correct'] ?? 0))) : null,
				'explanation' => $quiz ? mb_substr(trim((string)($p['explanation'] ?? '')), 0, 200) : '',
				'closeHours' => max(0, min(720, (int)($p['closeHours'] ?? 0))),
				'save' => (bool)($p['save'] ?? true),
			];
		}
		$buttons = [];
		foreach (array_slice((array)($in['buttons'] ?? []), 0, 12) as $b) {
			$text = trim((string)($b['text'] ?? ''));
			$url = trim((string)($b['url'] ?? ''));
			if ($text === '' && $url === '') {
				continue;
			}
			if ($text === '' || !preg_match('#^(https?://|tg://)\S+$#i', $url)) {
				throw new ValidationException('Jeder Knopf braucht eine Beschriftung und einen Link (https://…).');
			}
			$buttons[] = ['text' => mb_substr($text, 0, 64), 'url' => mb_substr($url, 0, 1000), 'newRow' => !empty($b['newRow'])];
		}
		if ($buttons !== []) {
			$out['buttons'] = $buttons;
		}
		if (array_key_exists('footer', $in) && $in['footer'] === false) {
			$out['footer'] = false;
		}
		if (array_key_exists('linkRefs', $in) && $in['linkRefs'] !== null && $in['linkRefs'] !== '') {
			$out['linkRefs'] = (bool)$in['linkRefs'];
		}
		if (array_key_exists('watermark', $in) && $in['watermark'] === false) {
			$out['watermark'] = false;
		}
		$deleteAfter = (int)($in['deleteAfter'] ?? 0);
		if ($deleteAfter > 0) {
			$out['deleteAfter'] = min($deleteAfter, ActionService::MAX_DELETE_MINUTES);
		}
		$live = $in['live'] ?? null;
		if (is_array($live) && !empty($live['enabled'])) {
			$out['live'] = [
				'enabled' => true,
				'interval' => max(5, min(1440, (int)($live['interval'] ?? 15))),
				'finalText' => mb_substr(trim((string)($live['finalText'] ?? '')), 0, 1000),
			];
		}
		$vi = $in['verseImage'] ?? null;
		if (is_array($vi) && !empty($vi['enabled'])) {
			$format = (string)($vi['format'] ?? 'square');
			$color = (string)($vi['color'] ?? '#ffffff');
			$out['verseImage'] = [
				'enabled' => true,
				'format' => isset(ImageService::FORMATS[$format]) ? $format : 'square',
				'font' => ($vi['font'] ?? 'serif') === 'sans' ? 'sans' : 'serif',
				'color' => preg_match('/^#[0-9a-f]{6}$/i', $color) ? $color : '#ffffff',
				'shade' => max(0, min(85, (int)($vi['shade'] ?? 45))),
				'backgroundCollectionId' => !empty($vi['backgroundCollectionId']) ? (int)$vi['backgroundCollectionId'] : null,
				'translation' => (bool)($vi['translation'] ?? true),
				'saveFolder' => mb_substr(trim((string)($vi['saveFolder'] ?? '')), 0, 500),
			];
		}
		$topics = [];
		foreach ((array)($in['topics'] ?? []) as $t) {
			$t = mb_substr(trim((string)$t), 0, 40);
			if ($t !== '' && !in_array(mb_strtolower($t), array_map('mb_strtolower', $topics), true)) {
				$topics[] = $t;
			}
		}
		if ($topics !== []) {
			$out['topics'] = array_slice($topics, 0, 10);
		}
		$repost = (int)($in['repostDays'] ?? 0);
		if ($repost > 0) {
			$out['repostDays'] = min($repost, 1095);
		}
		// nicht im Feed der Website zeigen
		if (!empty($in['noFeed'])) {
			$out['noFeed'] = true;
		}
		// erster Tag der Zählung bis Schawuot für {omer}
		$omer = trim((string)($in['omerStart'] ?? ''));
		if ($omer !== '') {
			if (CivilDate::parse($omer) === null) {
				throw new ValidationException('Ungültiges Datum für den Beginn der Zählung.');
			}
			$out['omerStart'] = $omer;
		}
		return $out;
	}

	/**
	 * Termine eines Posts im Zeitraum; Folgeposts erben die Termine ihres vorherigen Posts.
	 *
	 * @return int[]
	 */
	public function occurrences(Post $post, int $from, int $until, int $depth = 0): array {
		$schedule = $post->getScheduleArray();
		if (!$post->getEnabled()) {
			return [];
		}
		if (($schedule['type'] ?? '') === 'follow') {
			if ($depth > 5) {
				return [];
			}
			$delay = (int)($schedule['delayMinutes'] ?? 0) * 60;
			$out = $post->getNextRun() !== null && $post->getNextRun() >= $from && $post->getNextRun() <= $until ? [$post->getNextRun()] : [];
			try {
				$leader = $this->mapper->findById((int)$schedule['afterPostId']);
			} catch (DoesNotExistException) {
				return $out;
			}
			foreach ($this->occurrences($leader, $from - $delay, $until - $delay, $depth + 1) as $ts) {
				if ($ts + $delay >= $from && !in_array($ts + $delay, $out, true)) {
					$out[] = $ts + $delay;
				}
			}
			sort($out);
			return $out;
		}
		if ($post->getNextRun() === null) {
			return [];
		}
		$maxRuns = $schedule['maxRuns'] ?? null;
		$remaining = $maxRuns !== null ? (int)$maxRuns - $post->getRunCount() : null;
		$out = [];
		if ($post->getNextRun() >= $from && $post->getNextRun() <= $until) {
			$out[] = $post->getNextRun();
		}
		try {
			$start = max($post->getNextRun(), $from - 1);
			foreach ($this->engine->upcoming($schedule, $start, 400, $this->locations->forPost($post), $remaining !== null ? $remaining - 1 : null) as $ts) {
				if ($ts > $until) {
					break;
				}
				if ($ts >= $from && !in_array($ts, $out, true)) {
					$out[] = $ts;
				}
			}
		} catch (InvalidScheduleException) {
		}
		return $out;
	}

	/**
	 * @throws ValidationException
	 */
	private function collectionId(mixed $value, string $kind): ?int {
		if ($value === null || $value === '' || $value === 0 || $value === '0') {
			return null;
		}
		try {
			$collection = $this->collections->findById((int)$value);
		} catch (DoesNotExistException) {
			$collection = null;
		}
		if ($collection === null || $collection->getKind() !== $kind) {
			throw new ValidationException($kind === Collection::VERSES ? 'Die gewählte Versliste gibt es nicht.' : 'Die gewählte Zufallssammlung gibt es nicht.');
		}
		return $collection->getId();
	}

	private function previewLocation(string $userId, ?int $channelId) {
		if ($channelId !== null && isset($this->access->rolesFor($userId)[$channelId])) {
			return $this->locations->forChannel($channelId, $userId);
		}
		return $this->settings->getUserLocation($userId);
	}

	private function reviewSnapshot(Post $post): string {
		$values = [];
		foreach (self::REVIEWED_FIELDS as $field) {
			$values[$field] = $post->{'get' . ucfirst($field)}();
		}
		return json_encode($values);
	}

	/**
	 * Freigabestatus nach einer Änderung setzen.
	 */
	private function applyApproval(Post $post, Channel $channel, string $userId, bool $changed): void {
		if (!$changed) {
			return;
		}
		$this->approvals->afterChange($post, $channel, $userId);
	}

	private function afterSave(Post $post, string $userId): void {
		$channel = $this->channelOf($post);
		$agent = $this->agentContext->active();
		if ($agent && !$post->getEnabled()) {
			// Entwürfe eines Agenten melden sich erst, wenn er sie einreicht
			return;
		}
		if ($channel->getRequireApproval() && $post->getApproval() === Post::PENDING) {
			$stage = $this->approvals->currentStage($post);
			$name = $this->access->displayName($userId);
			$this->notifications->notify(
				$this->approvals->stageMembers($channel, $stage),
				'approval_requested',
				['by' => $agent ? $this->agentContext->label($name) : $name, 'channel' => $channel->getName(),
					'stage' => $this->approvals->stageCount($channel) > 1 ? $this->approvals->stageName($channel, $stage) : ''],
				$post,
				// Arbeitet ein Agent, soll auch die Person hinter ihm Bescheid bekommen
				$agent ? null : $userId,
			);
		} elseif ($post->getApproval() === Post::APPROVED) {
			$this->notifications->dismiss('approval_requested', $post);
		}
	}

	/**
	 * @throws ValidationException
	 */
	private function apply(Post $post, array $data, bool $isNew, string $userId): void {
		$before = $isNew ? '' : $this->reviewSnapshot($post);

		// Kanal: Mitarbeit im Zielkanal nötig
		$channelId = array_key_exists('channelId', $data) ? $data['channelId'] : $post->getChannelId();
		if ($channelId === null || $channelId === '') {
			throw new ValidationException('Bitte einen Kanal auswählen.');
		}
		try {
			$channel = $this->channels->get((int)$channelId, $userId);
		} catch (NotFoundException) {
			throw new ValidationException('Der gewählte Kanal existiert nicht oder ist für dich nicht freigegeben.');
		}
		$this->access->require($channel, $userId, AccessService::EDITOR, 'Du darfst in diesem Kanal keine Posts anlegen.');
		$post->setChannelId((int)$channelId);

		// Inhalt
		$parseMode = (string)($data['parseMode'] ?? $post->getParseMode());
		$parseMode = $parseMode === 'plain' ? 'plain' : 'HTML';
		$content = array_key_exists('content', $data) ? (string)$data['content'] : (string)$post->getContent();
		$content = str_replace(["\r\n", "\r"], "\n", $content);
		if (mb_strlen($content) > 20000) {
			throw new ValidationException('Der Text ist zu lang.');
		}
		$post->setParseMode($parseMode);
		$post->setContent($content);

		// Datei: wird im Namen der bearbeitenden Person aus deren Dateien gewählt
		if (array_key_exists('mediaPath', $data) || array_key_exists('mediaFileId', $data)) {
			$path = $data['mediaPath'] ?? null;
			$fileId = isset($data['mediaFileId']) && $data['mediaFileId'] !== '' ? (int)$data['mediaFileId'] : null;
			if (($path === null || $path === '') && $fileId === null) {
				$post->setMediaPath(null);
				$post->setMediaFileId(null);
				$post->setMediaOwner(null);
			} elseif ($fileId === null || $fileId !== $post->getMediaFileId()) {
				$file = $this->media->resolve($userId, $fileId, $path !== null ? (string)$path : null);
				$this->media->plan($file, (string)($data['mediaType'] ?? 'auto'));
				$post->setMediaPath($this->media->relativePath($userId, $file));
				$post->setMediaFileId($file->getId());
				// Die Datei wird beim Senden aus den Dateien dieser Person gelesen
				$post->setMediaOwner($userId);
			}
		}
		$mediaType = (string)($data['mediaType'] ?? $post->getMediaType());
		$post->setMediaType(in_array($mediaType, MediaService::TYPES, true) ? $mediaType : 'auto');
		$hasMedia = $post->getMediaPath() !== null && $post->getMediaPath() !== '';

		// Bausteine: Versliste und Zufallssammlung
		if (array_key_exists('verseCollectionId', $data)) {
			$post->setVerseCollectionId($this->collectionId($data['verseCollectionId'], Collection::VERSES));
		}
		if (array_key_exists('verseMode', $data) || $isNew) {
			$mode = (string)($data['verseMode'] ?? 'day');
			$post->setVerseMode(isset(BlockService::VERSE_MODES[$mode]) ? $mode : 'day');
		}
		if (array_key_exists('poolCollectionId', $data)) {
			$post->setPoolCollectionId($this->collectionId($data['poolCollectionId'], Collection::POOL));
		}
		if (array_key_exists('poolMode', $data) || $isNew) {
			$mode = (string)($data['poolMode'] ?? 'shuffle');
			$post->setPoolMode(isset(BlockService::POOL_MODES[$mode]) ? $mode : 'shuffle');
		}
		// Weitere Optionen (Umfrage, Knöpfe, Aufräumen, Countdown, Versbild, Themen …)
		if (array_key_exists('options', $data)) {
			$system = array_intersect_key($post->getOptionsArray(), array_flip(self::SYSTEM_OPTIONS));
			$post->setOptionsArray($this->normalizeOptions(is_array($data['options']) ? $data['options'] : []) + $system);
		}
		if (array_key_exists('seriesId', $data)) {
			$sid = $data['seriesId'] === null || $data['seriesId'] === '' ? null : (int)$data['seriesId'];
			if ($sid !== null && !$this->series->exists($sid)) {
				throw new ValidationException('Die gewählte Reihe gibt es nicht.');
			}
			$post->setSeriesId($sid);
		}
		if (array_key_exists('eventId', $data)) {
			$post->setEventId($data['eventId'] === null || $data['eventId'] === '' ? null : (int)$data['eventId']);
		}
		$isPoll = $post->option('kind') === 'poll';

		$hasVerse = $post->getVerseCollectionId() !== null;
		$hasPool = $post->getPoolCollectionId() !== null;
		if (!$hasVerse && preg_match(BlockService::VERSE_PATTERN, $content)) {
			throw new ValidationException('Der Text enthält {vers}. Bitte unter „Bausteine“ eine Versliste wählen – oder einen festen Vers wie {vers:Joh 3,16} schreiben.');
		}
		if (!$hasPool && preg_match(BlockService::POOL_PATTERN, $content)) {
			throw new ValidationException('Der Text enthält {zufall}. Bitte unter „Bausteine“ eine Zufallssammlung wählen.');
		}

		$visible = $parseMode === 'HTML'
			? TelegramHtml::visibleLength(TelegramHtml::sanitize($content))
			: TelegramHtml::plainLength(trim($content));
		if ($isPoll && $visible === 0) {
			throw new ValidationException('Bitte die Frage der Umfrage als Text eingeben.');
		}
		if ($visible === 0 && !$hasMedia && !$hasVerse && !$hasPool) {
			throw new ValidationException('Bitte einen Text eingeben, eine Datei anhängen oder einen Baustein wählen.');
		}
		if ($visible > SenderService::TEXT_LIMIT) {
			throw new ValidationException(sprintf('Der Text ist zu lang: %d von höchstens %d Zeichen.', $visible, SenderService::TEXT_LIMIT));
		}

		// Titel
		$title = trim((string)($data['title'] ?? $post->getTitle()));
		if ($title === '') {
			$plain = trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			$firstLine = trim(strtok($plain, "\n") ?: '');
			$title = $firstLine !== '' ? mb_substr($firstLine, 0, 60) : match (true) {
				$hasMedia => basename((string)$post->getMediaPath()),
				$hasVerse && $post->getVerseMode() === 'week' => 'Vers der Woche',
				$hasVerse => 'Vers des Tages',
				$hasPool => 'Zufallsbeitrag',
				default => 'Ohne Titel',
			};
		}
		$post->setTitle(mb_substr($title, 0, 255));

		// Optionen
		foreach (['silent', 'protect', 'disablePreview', 'pin'] as $flag) {
			if (array_key_exists($flag, $data)) {
				$post->{'set' . ucfirst($flag)}((bool)$data[$flag]);
			}
		}

		// Zeitplan
		$oldSchedule = (string)$post->getSchedule();
		$wasEnabled = !$isNew && (bool)$post->getEnabled();
		if (array_key_exists('schedule', $data) || $isNew) {
			if (!is_array($data['schedule'] ?? null)) {
				throw new ValidationException('Bitte einen Zeitplan festlegen.');
			}
			try {
				$schedule = $this->engine->normalize(
					$data['schedule'],
					$this->settings->getUserTimezone($userId),
					time(),
					$this->locations->forPost($post),
				);
			} catch (InvalidScheduleException $e) {
				throw new ValidationException($e->getMessage());
			}
			if ($schedule['type'] === 'follow') {
				$this->checkFollow($post, (int)$schedule['afterPostId'], $userId);
				$post->setFollowPostId((int)$schedule['afterPostId']);
			} else {
				$post->setFollowPostId(null);
			}
			$post->setSchedule(json_encode($schedule, JSON_UNESCAPED_UNICODE));
		}
		$enabled = array_key_exists('enabled', $data) ? (bool)$data['enabled'] : ($isNew ? true : (bool)$post->getEnabled());
		$post->setEnabled($enabled);
		if ($enabled) {
			$this->clearDraftMarks($post);
		}

		$scheduleChanged = $isNew || $oldSchedule !== (string)$post->getSchedule() || $before !== $this->reviewSnapshot($post);
		if ($scheduleChanged || ($enabled && !$wasEnabled) || ($post->getNextRun() !== null && $post->getNextRun() < time() && $post->getRetryCount() === 0)) {
			try {
				$next = $this->computeNext($post, time());
			} catch (InvalidScheduleException $e) {
				throw new ValidationException($e->getMessage());
			}
			if ($enabled && $next === null && !ScheduleEngine::isTriggered($post->getScheduleArray())) {
				throw new ValidationException('Für diesen Zeitplan gibt es keinen Termin in der Zukunft. Bitte Datum, Uhrzeit oder Enddatum prüfen.');
			}
			$post->setNextRun($next);
			$post->setRetryCount(0);
			$post->setRetryOccurrence(null);
		}

		// Freigabe
		$this->applyApproval($post, $channel, $userId, $isNew || $before !== $this->reviewSnapshot($post));
		$post->setUpdatedBy($userId);
	}
}
