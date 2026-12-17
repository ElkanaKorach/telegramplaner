<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\Post;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\IURLGenerator;

/**
 * Was ein Agent tun kann. Alles läuft über dieselben Dienste wie die Oberfläche und damit mit den Rechten
 * der Person, der der Zugang gehört – zusätzlich begrenzt durch die Berechtigungen und Kanäle des Zugangs.
 * Ein Agent ändert nur Posts, die er selbst angelegt hat, und gibt nie selbst frei.
 */
class AgentService {
	public const MAX_UPLOAD = 20 * 1024 * 1024;
	public const UPLOAD_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
		'webp' => 'image/webp', 'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4',
		'ogg' => 'audio/ogg', 'pdf' => 'application/pdf'];

	/** Felder, die ein Agent an einem Post setzen darf */
	private const POST_FIELDS = ['channelId', 'title', 'content', 'parseMode', 'schedule', 'silent', 'protect', 'disablePreview',
		'pin', 'options', 'verseCollectionId', 'verseMode', 'poolCollectionId', 'poolMode', 'seriesId', 'eventId', 'mediaPath', 'mediaType'];
	public const STATUSES = ['draft', 'submitted', 'active'];

	public function __construct(
		private PostService $posts,
		private ChannelService $channels,
		private CollectionService $collections,
		private AccessService $access,
		private ApprovalService $approvals,
		private NotificationService $notifications,
		private SettingsService $settings,
		private LogEntryMapper $log,
		private AgentContext $context,
		private AgentAuthService $auth,
		private IRootFolder $rootFolder,
		private IURLGenerator $url,
	) {
	}

	// ---------- Auskunft ----------

	public function me(array $key): array {
		return [
			'agent' => [
				'id' => $key['id'],
				'name' => $key['name'],
				'scopes' => $key['scopes'],
				'channelIds' => $key['channelIds'],
				'expiresAt' => $key['expiresAt'],
				'mediaFolder' => in_array('media', $key['scopes'], true) ? $key['mediaFolder'] : null,
				'limits' => [
					'requestsPerMinute' => $key['rateLimit'],
					'postsPerDay' => $key['dailyLimit'],
					'postsToday' => $this->auth->createdToday($key),
				],
			],
			'owner' => ['id' => $key['owner'], 'name' => $this->access->displayName($key['owner'])],
			'api' => ['version' => 1, 'openapi' => $this->url->linkToRouteAbsolute('telegramplaner.agent_api.openapi')],
		];
	}

	public function channels(array $key): array {
		$out = [];
		foreach ($key['roles'] as $cid => $role) {
			try {
				$c = $this->channels->getById((int)$cid);
			} catch (NotFoundException) {
				continue;
			}
			$out[] = [
				'id' => (int)$cid,
				'name' => $c->getName(),
				'requireApproval' => (bool)$c->getRequireApproval(),
				'approvalStages' => $c->getRequireApproval() ? $this->approvals->stageCount($c) : 0,
				'canWrite' => AccessService::atLeast($role, AccessService::EDITOR),
			];
		}
		return $out;
	}

	public function collections(array $key): array {
		$this->need($key, ['read', 'draft', 'submit', 'schedule']);
		return array_map(static fn ($c) => ['id' => $c->getId(), 'name' => $c->getName(), 'kind' => $c->getKind()],
			$this->collections->list($key['owner']));
	}

	// ---------- Posts ----------

	public function listPosts(array $key, array $q): array {
		$readAll = in_array('read', $key['scopes'], true);
		if (!$readAll) {
			$this->need($key, ['draft', 'submit', 'schedule', 'send', 'delete']);
		}
		$channelFilter = isset($q['channelId']) && $q['channelId'] !== '' ? (int)$q['channelId'] : null;
		$status = (string)($q['status'] ?? 'all');
		$mine = !$readAll || filter_var($q['mine'] ?? false, FILTER_VALIDATE_BOOLEAN);
		$out = [];
		foreach ($this->posts->list($key['owner']) as $post) {
			if (!in_array($post->getChannelId(), $key['channelIds'], true)) {
				continue;
			}
			if ($channelFilter !== null && $post->getChannelId() !== $channelFilter) {
				continue;
			}
			if ($mine && !$this->isOwn($post, $key)) {
				continue;
			}
			$item = $this->present($post, $key);
			if ($status !== 'all' && $item['status'] !== $status) {
				continue;
			}
			$out[] = $item;
		}
		usort($out, static fn ($a, $b) => ($b['updatedAt'] <=> $a['updatedAt']) ?: ($b['id'] <=> $a['id']));
		$limit = max(1, min(200, (int)($q['limit'] ?? 50)));
		$offset = max(0, (int)($q['offset'] ?? 0));
		return ['total' => count($out), 'posts' => array_slice($out, $offset, $limit)];
	}

	/**
	 * @throws AgentApiException|NotFoundException
	 */
	public function getPost(array $key, int $id): array {
		$post = $this->loadAllowed($key, $id);
		if (!in_array('read', $key['scopes'], true) && !$this->isOwn($post, $key)) {
			throw new AgentApiException(403, 'Ohne die Berechtigung „Lesen“ sieht dieser Agent nur eigene Posts.', [], 'scope_missing');
		}
		return $this->present($post, $key);
	}

	/**
	 * @throws AgentApiException|ValidationException|NotFoundException
	 */
	public function createPost(array $key, array $in): array {
		$status = (string)($in['status'] ?? 'draft');
		$this->needForStatus($key, $status);
		if (!in_array((int)($in['channelId'] ?? 0), $key['channelIds'], true)) {
			throw new AgentApiException(403, 'In diesem Kanal darf der Agent nicht arbeiten. Erlaubt: ' . implode(', ', $key['channelIds']) . '.', [], 'channel_not_allowed');
		}
		if ($this->auth->createdToday($key) >= $key['dailyLimit']) {
			throw new AgentApiException(429, sprintf('Tageslimit erreicht: höchstens %d neue Posts in 24 Stunden.', $key['dailyLimit']), ['Retry-After' => '3600'], 'daily_limit');
		}
		$data = $this->clean($key, $in);
		if (!isset($data['schedule'])) {
			if ($status === 'active') {
				throw new ValidationException('Für einen aktiven Post bitte einen Zeitplan („schedule“) angeben.');
			}
			// Entwurf ohne Termin: Platzhalter, den der Mensch beim Prüfen festlegt
			$data['schedule'] = ['type' => 'once', 'date' => date('Y-m-d', time() + 86400), 'time' => '09:00'];
		}
		$data['enabled'] = $status === 'active';

		$this->context->enter($key);
		try {
			$post = $this->posts->create($key['owner'], $data);
			$marks = ['agent' => ['id' => $key['id'], 'name' => $key['name']]];
			if ($status !== 'active') {
				$marks['agentDraft'] = true;
			}
			$post = $this->posts->setSystemOptions((int)$post->getId(), $marks);
			if ($status === 'submitted') {
				$post = $this->doSubmit($key, $post);
			}
		} finally {
			$this->context->leave();
		}
		return $this->present($this->posts->get((int)$post->getId(), $key['owner']), $key);
	}

	/**
	 * @throws AgentApiException|ValidationException|NotFoundException
	 */
	public function updatePost(array $key, int $id, array $in): array {
		$post = $this->loadOwn($key, $id);
		$channel = $this->channels->getById((int)$post->getChannelId());
		$hasSchedule = in_array('schedule', $key['scopes'], true);
		if ($post->getEnabled() && !$hasSchedule && !$channel->getRequireApproval()) {
			throw new AgentApiException(403, 'Dieser Post ist aktiv. Ändern darf der Agent nur Entwürfe (oder mit der Berechtigung „Direkt planen“).', [], 'post_active');
		}
		$this->need($key, ['draft', 'submit', 'schedule']);
		if (isset($in['channelId']) && !in_array((int)$in['channelId'], $key['channelIds'], true)) {
			throw new AgentApiException(403, 'In diesen Kanal darf der Agent keine Posts verschieben.', [], 'channel_not_allowed');
		}
		$status = isset($in['status']) ? (string)$in['status'] : null;
		if ($status !== null) {
			$this->needForStatus($key, $status);
		}
		$data = $this->clean($key, $in);
		if ($status === 'active') {
			$data['enabled'] = true;
		} elseif ($status === 'draft') {
			$data['enabled'] = false;
		}

		$this->context->enter($key);
		try {
			$updated = $this->posts->update($id, $key['owner'], $data);
			$marks = ['agentSubmitted' => null];
			if (!$updated->getEnabled()) {
				$marks['agentDraft'] = true;
			}
			$updated = $this->posts->setSystemOptions($id, $marks);
			if ($status === 'submitted') {
				$updated = $this->doSubmit($key, $updated);
			}
		} finally {
			$this->context->leave();
		}
		return $this->present($this->posts->get($id, $key['owner']), $key);
	}

	/**
	 * Zur Prüfung einreichen.
	 *
	 * @throws AgentApiException|ValidationException|NotFoundException
	 */
	public function submit(array $key, int $id): array {
		$this->need($key, ['submit']);
		$post = $this->loadOwn($key, $id);
		$this->context->enter($key);
		try {
			$this->doSubmit($key, $post);
		} finally {
			$this->context->leave();
		}
		return $this->present($this->posts->get($id, $key['owner']), $key);
	}

	/**
	 * @throws AgentApiException|ValidationException|NotFoundException
	 */
	public function send(array $key, int $id): array {
		$this->need($key, ['send']);
		$post = $this->loadOwn($key, $id);
		$channel = $this->channels->getById((int)$post->getChannelId());
		if (!$this->posts->isCleared($post, $channel)) {
			throw new AgentApiException(409, 'Dieser Post wartet auf die Freigabe durch einen Menschen und wird nicht gesendet.', [], 'approval_required');
		}
		$this->context->enter($key);
		try {
			$result = $this->posts->sendNow($id, $key['owner']);
		} finally {
			$this->context->leave();
		}
		return ['sent' => true, 'messageId' => $result['messageId'], 'note' => $result['note'] ?? null];
	}

	/**
	 * @throws AgentApiException|ValidationException|NotFoundException
	 */
	public function deletePost(array $key, int $id): array {
		$this->need($key, ['delete']);
		$this->loadOwn($key, $id);
		$this->context->enter($key);
		try {
			$this->posts->delete($id, $key['owner']);
		} finally {
			$this->context->leave();
		}
		return ['deleted' => true, 'note' => 'Der Post liegt im Papierkorb und kann 30 Tage lang wiederhergestellt werden.'];
	}

	// ---------- Vorschau, Termine, Verlauf ----------

	/**
	 * @throws AgentApiException|ValidationException
	 */
	public function preview(array $key, array $in): array {
		$this->need($key, ['read', 'draft', 'submit', 'schedule']);
		$channelId = isset($in['channelId']) && $in['channelId'] !== '' ? (int)$in['channelId'] : null;
		if ($channelId !== null && !in_array($channelId, $key['channelIds'], true)) {
			throw new AgentApiException(403, 'In diesem Kanal darf der Agent nicht arbeiten.', [], 'channel_not_allowed');
		}
		$schedule = is_array($in['schedule'] ?? null) ? $in['schedule'] : null;
		$blocks = array_intersect_key($in, array_flip(['verseCollectionId', 'verseMode', 'poolCollectionId', 'poolMode']));
		$text = $this->posts->previewText($key['owner'], (string)($in['content'] ?? ''), (string)($in['parseMode'] ?? 'HTML'), $schedule, 0, $channelId, $blocks);
		$out = ['html' => $text['html'], 'length' => $text['length']];
		if ($schedule !== null) {
			$s = $this->posts->previewSchedule($key['owner'], $schedule, 5, 0, $channelId);
			$out['schedule'] = $s['schedule'];
			$out['summary'] = $s['summary'];
			$out['next'] = array_map(fn ($ts) => $this->iso($ts, $s['timezone']), $s['occurrences']);
		}
		return $out;
	}

	public function upcoming(array $key, int $days): array {
		$this->need($key, ['read']);
		$data = $this->posts->upcoming($key['owner'], $days);
		$out = [];
		foreach ($data['items'] as $i) {
			if (!in_array((int)$i['channelId'], $key['channelIds'], true)) {
				continue;
			}
			$out[] = [
				'postId' => $i['postId'],
				'title' => $i['title'],
				'channelId' => $i['channelId'],
				'at' => $i['timestamp'],
				'atIso' => $this->iso((int)$i['timestamp'], $data['timezone']),
				'approval' => $i['approval'],
			];
		}
		return $out;
	}

	public function log(array $key, array $q): array {
		$this->need($key, ['read']);
		$channelIds = $key['channelIds'];
		if (isset($q['channelId']) && $q['channelId'] !== '') {
			$channelIds = array_values(array_intersect($channelIds, [(int)$q['channelId']]));
		}
		$limit = max(1, min(200, (int)($q['limit'] ?? 50)));
		$postId = isset($q['postId']) && $q['postId'] !== '' ? (int)$q['postId'] : null;
		$status = isset($q['status']) && $q['status'] !== '' ? (string)$q['status'] : null;
		$entries = $channelIds === [] ? [] : $this->log->findForChannels($channelIds, $limit, max(0, (int)($q['offset'] ?? 0)), $postId, $status, null);
		return array_map(fn ($e) => [
			'id' => $e->getId(),
			'postId' => $e->getPostId(),
			'channelId' => $e->getChannelId(),
			'title' => $e->getPostTitle(),
			'sentAt' => $e->getSentAt(),
			'sentAtIso' => $e->getSentAt() !== null ? $this->iso((int)$e->getSentAt()) : null,
			'status' => $e->getStatus(),
			'error' => $e->getError(),
			'messageId' => $e->getMessageId(),
			'content' => $e->getContent(),
		], $entries);
	}

	// ---------- Dateien ----------

	/**
	 * Datei in den Ordner des Agenten speichern.
	 *
	 * @throws AgentApiException|ValidationException
	 */
	public function upload(array $key, string $name, string $content): array {
		$this->need($key, ['media']);
		$name = trim(str_replace(['/', '\\', "\0"], '', $name));
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		if ($name === '' || $name[0] === '.' || !isset(self::UPLOAD_TYPES[$ext])) {
			throw new ValidationException('Erlaubt sind Dateien mit der Endung ' . implode(', ', array_keys(self::UPLOAD_TYPES)) . '.');
		}
		if ($content === '') {
			throw new ValidationException('Die Datei ist leer.');
		}
		if (strlen($content) > self::MAX_UPLOAD) {
			throw new ValidationException('Die Datei ist größer als 20 MB.');
		}
		$detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: '';
		$expected = self::UPLOAD_TYPES[$ext];
		$alternatives = ['ogg' => ['application/ogg', 'video/ogg'], 'm4a' => ['video/mp4', 'audio/x-m4a'], 'mp3' => ['application/octet-stream']];
		if ($detected !== $expected && explode('/', $detected)[0] !== explode('/', $expected)[0] && !in_array($detected, $alternatives[$ext] ?? [], true)) {
			throw new ValidationException('Der Inhalt passt nicht zur Endung .' . $ext . ' (erkannt: ' . $detected . ').');
		}
		$folder = $this->mediaFolder($key, true);
		$base = pathinfo($name, PATHINFO_FILENAME);
		$candidate = mb_substr($base, 0, 120) . '.' . $ext;
		for ($i = 2; $folder->nodeExists($candidate); $i++) {
			$candidate = mb_substr($base, 0, 120) . '-' . $i . '.' . $ext;
		}
		$file = $folder->newFile($candidate, $content);
		$path = rtrim($key['mediaFolder'], '/') . '/' . $file->getName();
		return ['path' => $path, 'name' => $file->getName(), 'size' => $file->getSize(), 'mimeType' => $file->getMimetype()];
	}

	// ---------- intern ----------

	/**
	 * @throws AgentApiException|ValidationException|NotFoundException
	 */
	private function doSubmit(array $key, Post $post): Post {
		$channel = $this->channels->getById((int)$post->getChannelId());
		$by = $this->context->label($this->access->displayName($key['owner']));
		if ($channel->getRequireApproval()) {
			// Im Freigabe-Kanal: aktiv und wartend – gesendet wird erst nach der Freigabe durch Menschen
			if (!$post->getEnabled()) {
				$post = $this->posts->setEnabled((int)$post->getId(), $key['owner'], true);
			}
			$post = $this->posts->setSystemOptions((int)$post->getId(), ['agentDraft' => null, 'agentSubmitted' => time()]);
			if ($post->getApproval() === Post::PENDING) {
				$stage = $this->approvals->currentStage($post);
				$this->notifications->notify($this->approvals->stageMembers($channel, $stage), 'approval_requested', [
					'by' => $by, 'channel' => $channel->getName(),
					'stage' => $this->approvals->stageCount($channel) > 1 ? $this->approvals->stageName($channel, $stage) : '',
				], $post);
			}
			return $post;
		}
		// Ohne Freigabe-Kanal: bleibt Entwurf, die Verantwortlichen prüfen und aktivieren
		if ($post->getEnabled()) {
			return $post;
		}
		$post = $this->posts->setSystemOptions((int)$post->getId(), ['agentDraft' => true, 'agentSubmitted' => time()]);
		$recipients = array_merge([$key['owner']], $this->access->usersWithRole($channel, AccessService::MODERATOR));
		$this->notifications->notify($recipients, 'agent_submitted', ['by' => $by, 'channel' => $channel->getName()], $post);
		return $post;
	}

	/**
	 * Eingaben auf erlaubte Felder begrenzen; Dateien nur aus dem Ordner des Agenten.
	 *
	 * @throws AgentApiException|ValidationException
	 */
	private function clean(array $key, array $in): array {
		$data = array_intersect_key($in, array_flip(self::POST_FIELDS));
		if (isset($data['channelId'])) {
			$data['channelId'] = (int)$data['channelId'];
		}
		if (array_key_exists('mediaPath', $data) && $data['mediaPath'] !== null && $data['mediaPath'] !== '') {
			$this->need($key, ['media']);
			$path = '/' . ltrim(str_replace('\\', '/', (string)$data['mediaPath']), '/');
			$folder = rtrim($key['mediaFolder'], '/') . '/';
			if (preg_match('#(^|/)\.\.?(/|$)#', $path) || !str_starts_with($path, $folder)) {
				throw new AgentApiException(403, 'Dateien darf der Agent nur aus seinem Ordner „' . $key['mediaFolder'] . '“ anhängen.', [], 'media_outside_folder');
			}
			$data['mediaPath'] = $path;
		}
		if (isset($data['options']) && is_array($data['options']) && isset($data['options']['verseImage']) && is_array($data['options']['verseImage'])) {
			// Kopien des Versbilds nur in den eigenen Ordner
			$data['options']['verseImage']['saveFolder'] = in_array('media', $key['scopes'], true) && !empty($data['options']['verseImage']['saveFolder'])
				? $key['mediaFolder'] : '';
		}
		return $data;
	}

	/**
	 * @throws AgentApiException
	 */
	private function needForStatus(array $key, string $status): void {
		match ($status) {
			'draft' => $this->need($key, ['draft', 'submit', 'schedule']),
			'submitted' => $this->need($key, ['submit']),
			'active' => $this->need($key, ['schedule']),
			default => throw new AgentApiException(422, 'Unbekannter Status „' . $status . '“. Möglich: draft, submitted, active.', [], 'invalid_status'),
		};
	}

	/**
	 * @param string[] $anyOf
	 * @throws AgentApiException
	 */
	private function need(array $key, array $anyOf): void {
		if (array_intersect($anyOf, $key['scopes']) !== []) {
			return;
		}
		$labels = array_map(static fn ($s) => '„' . AgentKeyService::SCOPES[$s]['label'] . '“', $anyOf);
		throw new AgentApiException(403, 'Dafür fehlt dem Agenten die Berechtigung ' . implode(' oder ', $labels) . '.', [], 'scope_missing');
	}

	/**
	 * @throws NotFoundException
	 */
	private function loadAllowed(array $key, int $id): Post {
		$post = $this->posts->get($id, $key['owner']);
		if (!in_array($post->getChannelId(), $key['channelIds'], true)) {
			throw new NotFoundException('Post nicht gefunden.');
		}
		return $post;
	}

	/**
	 * @throws AgentApiException|NotFoundException
	 */
	private function loadOwn(array $key, int $id): Post {
		$post = $this->loadAllowed($key, $id);
		if (!$this->isOwn($post, $key)) {
			throw new AgentApiException(403, 'Der Agent darf nur Posts ändern, die er selbst angelegt hat.', [], 'not_own_post');
		}
		return $post;
	}

	private function isOwn(Post $post, array $key): bool {
		$agent = $post->option('agent');
		return is_array($agent) && (int)($agent['id'] ?? 0) === (int)$key['id'];
	}

	/**
	 * @throws ValidationException
	 */
	private function mediaFolder(array $key, bool $create): Folder {
		$userFolder = $this->rootFolder->getUserFolder($key['owner']);
		$path = ltrim($key['mediaFolder'], '/');
		try {
			$node = $userFolder->get($path);
			if (!$node instanceof Folder) {
				throw new ValidationException('„' . $key['mediaFolder'] . '“ ist kein Ordner.');
			}
			return $node;
		} catch (FilesNotFoundException) {
			if (!$create) {
				throw new ValidationException('Der Ordner „' . $key['mediaFolder'] . '“ fehlt.');
			}
			return $userFolder->newFolder($path);
		}
	}

	public function present(Post $post, array $key): array {
		$channel = null;
		try {
			$channel = $this->channels->getById((int)$post->getChannelId());
		} catch (NotFoundException) {
		}
		$requireApproval = $channel !== null && (bool)$channel->getRequireApproval();
		$agent = $post->option('agent');
		$tz = (string)($post->getScheduleArray()['timezone'] ?? 'UTC');
		return [
			'id' => (int)$post->getId(),
			'channelId' => $post->getChannelId(),
			'title' => $post->getTitle(),
			'content' => (string)$post->getContent(),
			'parseMode' => $post->getParseMode(),
			'status' => $this->status($post, $requireApproval),
			'enabled' => (bool)$post->getEnabled(),
			'approval' => $requireApproval ? $post->getApproval() : null,
			'reviewNote' => $requireApproval && $post->getApproval() === Post::REJECTED ? $post->getReviewNote() : null,
			'schedule' => $post->getScheduleArray(),
			'scheduleSummary' => $post->getScheduleSummary(),
			'nextRun' => $post->getNextRun(),
			'nextRunIso' => $post->getNextRun() !== null ? $this->iso((int)$post->getNextRun(), $tz) : null,
			'lastRun' => $post->getLastRun(),
			'lastStatus' => $post->getLastStatus(),
			'lastError' => $post->getLastError(),
			'runCount' => (int)$post->getRunCount(),
			'mediaPath' => $post->getMediaPath(),
			'options' => (object)array_diff_key($post->getOptionsArray(), array_flip(['agent', 'agentDraft', 'agentSubmitted', 'repostOf', 'eventStage'])),
			'createdByAgent' => is_array($agent) ? ['id' => (int)($agent['id'] ?? 0), 'name' => (string)($agent['name'] ?? '')] : null,
			'own' => $this->isOwn($post, $key),
			'author' => $this->access->displayName($post->getUserId()),
			'createdAt' => $post->getCreatedAt(),
			'updatedAt' => $post->getUpdatedAt(),
			'url' => $this->url->linkToRouteAbsolute('telegramplaner.page.indexpost', ['id' => $post->getId()]),
		];
	}

	private function status(Post $post, bool $requireApproval): string {
		if (!$post->getEnabled()) {
			if ($post->option('agentDraft')) {
				return $post->option('agentSubmitted') ? 'submitted' : 'draft';
			}
			return 'paused';
		}
		if ($requireApproval && $post->getApproval() === Post::REJECTED) {
			return 'rejected';
		}
		if ($requireApproval && $post->getApproval() !== Post::APPROVED) {
			return 'pending';
		}
		return $post->getNextRun() === null ? 'done' : 'scheduled';
	}

	private function iso(int $ts, ?string $tz = null): string {
		try {
			$zone = new \DateTimeZone($tz ?: 'UTC');
		} catch (\Throwable) {
			$zone = new \DateTimeZone('UTC');
		}
		return (new \DateTimeImmutable('@' . $ts))->setTimezone($zone)->format(DATE_ATOM);
	}
}
