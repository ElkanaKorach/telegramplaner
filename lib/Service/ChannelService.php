<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Share;
use OCA\TelegramPlaner\Db\ShareMapper;
use OCA\TelegramPlaner\Schedule\Location;
use OCA\TelegramPlaner\Telegram\TelegramClient;
use OCA\TelegramPlaner\Telegram\TelegramException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Share\IShare;

class ChannelService {
	public function __construct(
		private ChannelMapper $mapper,
		private PostMapper $postMapper,
		private ShareMapper $shares,
		private ICrypto $crypto,
		private TelegramClient $telegram,
		private AccessService $access,
		private ISearch $collaboratorSearch,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private ApprovalService $approvals,
		private \OCP\Files\IRootFolder $rootFolder,
		private \OCA\TelegramPlaner\Db\Store $store,
		private LinkService $links,
		private FeedService $feeds,
		private LocationResolver $locations,
	) {
	}

	/**
	 * Zusatzdaten eines Kanals entfernen (Reihen, Ereignisse, Papierkorb, Umfragen, geplante Aktionen).
	 */
	public function purgeChannelData(int $channelId): void {
		foreach (['tgp_series', 'tgp_events', 'tgp_trash', 'tgp_polls', 'tgp_actions', 'tgp_members', 'tgp_reactions', 'tgp_sightings', 'tgp_streams'] as $table) {
			$this->store->delete($table, ['channel_id' => $channelId]);
		}
		$this->links->deleteChannel($channelId);
	}

	/**
	 * Eigene und für den Benutzer freigegebene Kanäle.
	 *
	 * @return Channel[]
	 */
	public function list(string $userId): array {
		$channels = $this->mapper->findByIds($this->access->channelIds($userId));
		foreach ($channels as $channel) {
			$this->decorate($channel, $userId);
		}
		return $channels;
	}

	/**
	 * Kanal laden, wenn der Benutzer ihn sehen darf.
	 *
	 * @throws NotFoundException
	 */
	public function get(int $id, string $userId): Channel {
		$channel = $this->getById($id);
		if ($this->access->roleFor($channel, $userId) === null) {
			throw new NotFoundException('Kanal nicht gefunden.');
		}
		return $this->decorate($channel, $userId);
	}

	/**
	 * Kanal laden, wenn der Benutzer sein Eigentümer ist.
	 *
	 * @throws NotFoundException|ValidationException
	 */
	public function getOwned(int $id, string $userId): Channel {
		$channel = $this->get($id, $userId);
		$this->access->require($channel, $userId, AccessService::OWNER, 'Nur der Eigentümer des Kanals kann das ändern.');
		return $channel;
	}

	/**
	 * Kanal ohne Benutzerprüfung laden (Hintergrundjob).
	 *
	 * @throws NotFoundException
	 */
	public function getById(int $id): Channel {
		try {
			return $this->mapper->findById($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Kanal nicht gefunden.');
		}
	}

	/**
	 * @throws ValidationException
	 */
	public function create(string $userId, array $data): Channel {
		$channel = new Channel();
		$channel->setUserId($userId);
		$channel->setCreatedAt(time());
		$this->apply($channel, $data, true);
		$this->applyOptions($channel, $data, $userId);
		$channel->setUpdatedAt(time());
		$channel = $this->mapper->insert($channel);
		$this->access->invalidate();
		return $this->decorate($channel, $userId);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function update(int $id, string $userId, array $data): Channel {
		$channel = $this->getOwned($id, $userId);
		$this->apply($channel, $data, false);
		$this->applyOptions($channel, $data, $userId);
		$channel->setUpdatedAt(time());
		return $this->decorate($this->mapper->update($channel), $userId);
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function delete(int $id, string $userId): void {
		$channel = $this->getOwned($id, $userId);
		$count = $this->postMapper->countByChannel($id);
		if ($count > 0) {
			throw new ValidationException(sprintf('Der Kanal wird noch von %d Post(s) verwendet. Bitte diese zuerst löschen oder einem anderen Kanal zuordnen.', $count));
		}
		$this->shares->deleteByChannel($id);
		$this->purgeChannelData($id);
		$this->mapper->delete($channel);
		$this->access->invalidate();
	}

	/**
	 * Team eines Kanals vollständig ersetzen.
	 *
	 * @param array<array{type?:string,with?:string,role?:string}> $entries
	 * @throws NotFoundException|ValidationException
	 */
	public function setShares(int $id, string $userId, array $entries): Channel {
		$channel = $this->getOwned($id, $userId);
		$clean = [];
		foreach ($entries as $entry) {
			$type = (string)($entry['type'] ?? '');
			$with = trim((string)($entry['with'] ?? ''));
			$role = (string)($entry['role'] ?? AccessService::EDITOR);
			if (!in_array($role, AccessService::SHARE_ROLES, true)) {
				throw new ValidationException('Unbekannte Rolle.');
			}
			if ($type === Share::TYPE_USER) {
				if (!$this->userManager->userExists($with)) {
					throw new ValidationException('Benutzer „' . $with . '“ existiert nicht.');
				}
				if ($with === $channel->getUserId()) {
					continue;
				}
			} elseif ($type === Share::TYPE_GROUP) {
				if (!$this->groupManager->groupExists($with)) {
					throw new ValidationException('Gruppe „' . $with . '“ existiert nicht.');
				}
			} else {
				throw new ValidationException('Unbekannte Art der Freigabe.');
			}
			$clean[$type . ':' . $with] = [$type, $with, $role];
		}

		$this->shares->deleteByChannel($id);
		foreach ($clean as [$type, $with, $role]) {
			$share = new Share();
			$share->setChannelId($id);
			$share->setShareType($type);
			$share->setShareWith($with);
			$share->setRole($role);
			$share->setCreatedAt(time());
			$this->shares->insert($share);
		}
		$this->access->invalidate();
		return $this->decorate($channel, $userId);
	}

	/**
	 * Eigentum an eine andere Person übergeben. Der bisherige Eigentümer behält die Rolle „Freigeben“.
	 *
	 * @throws NotFoundException|ValidationException
	 */
	public function transfer(int $id, string $userId, string $newOwner): Channel {
		$channel = $this->getOwned($id, $userId);
		if ($newOwner === $userId) {
			throw new ValidationException('Du bist bereits Eigentümer.');
		}
		if (!$this->userManager->userExists($newOwner)) {
			throw new ValidationException('Benutzer „' . $newOwner . '“ existiert nicht.');
		}
		$this->reassignOwner($channel, $newOwner, $userId);
		return $this->decorate($channel, $userId);
	}

	/**
	 * Eigentümer wechseln (auch für die Bereinigung gelöschter Benutzer).
	 */
	public function reassignOwner(Channel $channel, string $newOwner, ?string $keepAsModerator): void {
		$entries = [];
		foreach ($this->shares->findByChannel($channel->getId()) as $share) {
			if ($share->getShareType() === Share::TYPE_USER && $share->getShareWith() === $newOwner) {
				continue;
			}
			$entries[] = $share;
		}
		$this->shares->deleteByChannel($channel->getId());
		foreach ($entries as $share) {
			$copy = new Share();
			$copy->setChannelId($channel->getId());
			$copy->setShareType($share->getShareType());
			$copy->setShareWith($share->getShareWith());
			$copy->setRole($share->getRole());
			$copy->setCreatedAt($share->getCreatedAt());
			$this->shares->insert($copy);
		}
		if ($keepAsModerator !== null) {
			$share = new Share();
			$share->setChannelId($channel->getId());
			$share->setShareType(Share::TYPE_USER);
			$share->setShareWith($keepAsModerator);
			$share->setRole(AccessService::MODERATOR);
			$share->setCreatedAt(time());
			$this->shares->insert($share);
		}
		$channel->setUserId($newOwner);
		$channel->setUpdatedAt(time());
		$this->mapper->update($channel);
		$this->access->invalidate();
	}

	/**
	 * Personen und Gruppen für das Team suchen (beachtet die Freigabe-Einstellungen von Nextcloud).
	 */
	public function searchSharees(string $term): array {
		$term = trim($term);
		if ($term === '') {
			return [];
		}
		[$results] = $this->collaboratorSearch->search($term, [IShare::TYPE_USER, IShare::TYPE_GROUP], false, 12, 0);
		$out = [];
		foreach (['exact', ''] as $bucket) {
			$source = $bucket === 'exact' ? ($results['exact'] ?? []) : $results;
			foreach (['users' => Share::TYPE_USER, 'groups' => Share::TYPE_GROUP] as $key => $type) {
				foreach ($source[$key] ?? [] as $item) {
					$with = (string)($item['value']['shareWith'] ?? '');
					if ($with === '' || isset($out[$type . ':' . $with])) {
						continue;
					}
					$out[$type . ':' . $with] = [
						'type' => $type,
						'with' => $with,
						'name' => (string)($item['label'] ?? $with),
						'subline' => $type === Share::TYPE_GROUP ? 'Gruppe' : (string)($item['shareWithDisplayNameUnique'] ?? $with),
					];
				}
			}
		}
		return array_values($out);
	}

	public function getToken(Channel $channel): string {
		$encrypted = (string)$channel->getBotToken();
		if ($encrypted === '') {
			throw new ValidationException('Für diesen Kanal ist kein Bot-Token hinterlegt.');
		}
		try {
			return $this->crypto->decrypt($encrypted);
		} catch (\Exception) {
			throw new ValidationException('Der Bot-Token konnte nicht entschlüsselt werden. Bitte den Token im Kanal neu eintragen.');
		}
	}

	/**
	 * Prüft Token und Chat und liefert Informationen zu Bot, Chat und Rechten.
	 *
	 * @throws ValidationException
	 */
	public function check(string $token, string $chatId, ?int $threadId = null): array {
		$chatId = self::normalizeChatId($chatId);
		$token = trim($token);
		try {
			$bot = $this->telegram->call($token, 'getMe');
		} catch (TelegramException $e) {
			throw new ValidationException('Bot-Token: ' . $e->getMessage());
		}
		try {
			$chat = $this->telegram->call($token, 'getChat', ['chat_id' => $chatId]);
		} catch (TelegramException $e) {
			throw new ValidationException('Kanal: ' . $e->getMessage());
		}

		$warnings = [];
		$member = null;
		try {
			$member = $this->telegram->call($token, 'getChatMember', ['chat_id' => $chat['id'], 'user_id' => $bot['id']]);
		} catch (TelegramException $e) {
			$warnings[] = 'Die Rechte des Bots konnten nicht geprüft werden: ' . $e->getMessage();
		}

		$type = (string)($chat['type'] ?? '');
		$status = (string)($member['status'] ?? '');
		$isAdmin = in_array($status, ['administrator', 'creator'], true);
		$canPost = match ($type) {
			'channel' => $status === 'creator' || ($isAdmin && ($member['can_post_messages'] ?? false)),
			'private' => true,
			default => in_array($status, ['member', 'administrator', 'creator', 'restricted'], true)
				&& ($status !== 'restricted' || ($member['can_send_messages'] ?? false)),
		};
		$canPin = match ($type) {
			'channel' => $status === 'creator' || ($isAdmin && ($member['can_edit_messages'] ?? false)),
			'private' => true,
			default => $status === 'creator' || ($isAdmin && ($member['can_pin_messages'] ?? false)),
		};

		if ($member !== null && !$canPost) {
			$warnings[] = $type === 'channel'
				? 'Der Bot ist kein Administrator mit dem Recht „Nachrichten senden“. Bitte in den Kanal-Einstellungen unter „Administratoren“ hinzufügen.'
				: 'Der Bot darf in diesem Chat keine Nachrichten senden.';
		}
		if ($member !== null && $canPost && !$canPin) {
			$warnings[] = $type === 'channel'
				? 'Hinweis: Zum Anpinnen braucht der Bot zusätzlich das Recht „Nachrichten bearbeiten“.'
				: 'Hinweis: Zum Anpinnen braucht der Bot das Recht „Nachrichten anheften“.';
		}
		if ($threadId !== null && !($chat['is_forum'] ?? false)) {
			$warnings[] = 'Eine Themen-ID ist angegeben, aber dieser Chat hat keine Themen.';
		}
		if ($type === 'private') {
			$warnings[] = 'Das ist ein Privatchat. Der Bot kann nur senden, wenn er dort zuvor gestartet wurde.';
		}

		$title = (string)($chat['title'] ?? trim(($chat['first_name'] ?? '') . ' ' . ($chat['last_name'] ?? '')));
		return [
			'bot' => [
				'id' => $bot['id'] ?? null,
				'username' => $bot['username'] ?? '',
				'name' => $bot['first_name'] ?? '',
			],
			'chat' => [
				'id' => $chat['id'] ?? null,
				'title' => $title,
				'type' => $type,
				'username' => $chat['username'] ?? null,
			],
			'member' => [
				'status' => $status,
				'canPost' => $canPost,
				'canPin' => $canPin,
				'canEdit' => $type !== 'channel' || $status === 'creator' || ($isAdmin && ($member['can_edit_messages'] ?? false)),
				'canDelete' => $type === 'private' || $status === 'creator' || ($isAdmin && ($member['can_delete_messages'] ?? false))
					|| ($type === 'channel' && $isAdmin && ($member['can_post_messages'] ?? false)),
			],
			'normalizedChatId' => $chatId,
			'warnings' => $warnings,
			'ok' => $member === null || $canPost,
		];
	}

	/**
	 * @throws ValidationException|NotFoundException
	 */
	public function sendTest(int $id, string $userId): array {
		$channel = $this->get($id, $userId);
		$this->access->require($channel, $userId, AccessService::MODERATOR, 'Testnachrichten dürfen nur Personen mit Freigaberecht senden.');
		$token = $this->getToken($channel);
		$params = [
			'chat_id' => $channel->getChatId(),
			'text' => "✅ <b>Testnachricht</b>\nDer Telegram-Planer in Nextcloud kann in diesen Kanal senden.",
			'parse_mode' => 'HTML',
			'disable_notification' => true,
		];
		if ($channel->getThreadId() !== null) {
			$params['message_thread_id'] = $channel->getThreadId();
		}
		try {
			$result = $this->telegram->call($token, 'sendMessage', $params);
		} catch (TelegramException $e) {
			throw new ValidationException($e->getMessage());
		}
		return ['messageId' => $result['message_id'] ?? null];
	}

	public static function normalizeChatId(string $chatId): string {
		$chatId = trim($chatId);
		if (preg_match('#^(?:https?://)?(?:t\.me|telegram\.me)/([A-Za-z0-9_]{4,})/?$#i', $chatId, $m)) {
			return '@' . $m[1];
		}
		if (preg_match('/^-?\d+$/', $chatId)) {
			return $chatId;
		}
		if ($chatId !== '' && $chatId[0] !== '@') {
			$chatId = '@' . $chatId;
		}
		return $chatId;
	}

	private function apply(Channel $channel, array $data, bool $isNew): void {
		$name = trim((string)($data['name'] ?? $channel->getName()));
		$chatId = self::normalizeChatId((string)($data['chatId'] ?? $channel->getChatId()));
		$token = trim((string)($data['botToken'] ?? ''));
		$threadId = array_key_exists('threadId', $data) ? $data['threadId'] : $channel->getThreadId();
		$threadId = ($threadId === '' || $threadId === null) ? null : (int)$threadId;

		if (!preg_match('/^(@[A-Za-z0-9_]{4,32}|-?\d{1,20})$/', $chatId)) {
			throw new ValidationException('Bitte eine gültige Chat-ID angeben: @kanalname, t.me-Link oder numerische ID (z. B. -1001234567890).');
		}
		if ($isNew && $token === '') {
			throw new ValidationException('Bitte den Bot-Token von @BotFather eintragen.');
		}
		if ($threadId !== null && $threadId < 1) {
			throw new ValidationException('Die Themen-ID muss eine positive Zahl sein.');
		}

		$effectiveToken = $token !== '' ? $token : $this->getToken($channel);
		$verify = (bool)($data['verify'] ?? true);
		if ($verify) {
			$info = $this->check($effectiveToken, $chatId, $threadId);
			$channel->setChatTitle(mb_substr($info['chat']['title'], 0, 255));
			$channel->setChatType($info['chat']['type']);
			$channel->setBotUsername($info['bot']['username']);
		}

		if ($name === '') {
			$name = $channel->getChatTitle() ?: $chatId;
		}

		if (array_key_exists('requireApproval', $data)) {
			$channel->setRequireApproval((bool)$data['requireApproval']);
		}
		if (array_key_exists('location', $data) && is_array($data['location'])) {
			$lat = $data['location']['latitude'] ?? '';
			$lon = $data['location']['longitude'] ?? '';
			$locName = mb_substr(trim((string)($data['location']['name'] ?? '')), 0, 120);
			if (($lat === '' || $lat === null) && ($lon === '' || $lon === null)) {
				$channel->setLatitude(null);
				$channel->setLongitude(null);
				$channel->setLocationName($locName !== '' ? $locName : null);
			} else {
				$loc = Location::fromValues(str_replace(',', '.', (string)$lat), str_replace(',', '.', (string)$lon));
				if ($loc === null) {
					throw new ValidationException('Bitte gültige Koordinaten angeben (Breite −90 bis 90, Länge −180 bis 180).');
				}
				$channel->setLatitude((string)round($loc->latitude, 6));
				$channel->setLongitude((string)round($loc->longitude, 6));
				$channel->setLocationName($locName !== '' ? $locName : null);
			}
		}
		$channel->setName(mb_substr($name, 0, 255));
		$channel->setChatId($chatId);
		$channel->setThreadId($threadId);
		if ($token !== '') {
			$channel->setBotToken($this->crypto->encrypt($token));
		}
	}

	/**
	 * Kanal-Optionen: Fußzeile mit Knöpfen, Bibelstellen-Links, Wasserzeichen, Wertetabelle,
	 * Inhaltsverzeichnis, altes Anpinnen lösen, Freigabestufen.
	 *
	 * @throws ValidationException
	 */
	private function applyOptions(Channel $channel, array $data, string $userId): void {
		if (!is_array($data['options'] ?? null)) {
			return;
		}
		$in = $data['options'];
		$opts = $channel->getOptionsArray();
		if (array_key_exists('footer', $in)) {
			$footer = trim(str_replace(["\r\n", "\r"], "\n", (string)$in['footer']));
			$opts['footer'] = $footer !== '' ? mb_substr($footer, 0, 1000) : null;
		}
		if (array_key_exists('footerButtons', $in)) {
			$buttons = [];
			foreach (array_slice((array)$in['footerButtons'], 0, 8) as $b) {
				$text = trim((string)($b['text'] ?? ''));
				$url = trim((string)($b['url'] ?? ''));
				if ($text === '' && $url === '') {
					continue;
				}
				if ($text === '' || !preg_match('#^(https?://|tg://)\S+$#i', $url)) {
					throw new ValidationException('Jeder Knopf der Fußzeile braucht eine Beschriftung und einen Link (https://…).');
				}
				$buttons[] = ['text' => mb_substr($text, 0, 64), 'url' => mb_substr($url, 0, 1000), 'newRow' => !empty($b['newRow'])];
			}
			$opts['footerButtons'] = $buttons !== [] ? $buttons : null;
		}
		if (array_key_exists('linkRefs', $in)) {
			$opts['linkRefs'] = (bool)$in['linkRefs'] ?: null;
		}
		if (array_key_exists('linkTarget', $in)) {
			$target = trim((string)$in['linkTarget']);
			if ($target !== '' && !preg_match('#^(bibleserver:[A-Z0-9]{2,8}|https?://\S+)$#', $target)) {
				throw new ValidationException('Unbekanntes Linkziel für Bibelstellen.');
			}
			$opts['linkTarget'] = $target !== '' && $target !== 'bibleserver:SLT' ? $target : null;
		}
		if (array_key_exists('unpinPrevious', $in)) {
			$opts['unpinPrevious'] = $in['unpinPrevious'] === false ? false : null;
		}
		foreach (['watermark', 'valuesFile'] as $key) {
			if (!array_key_exists($key, $in)) {
				continue;
			}
			$v = $in[$key];
			if (!is_array($v) || (empty($v['path']) && empty($v['fileId']))) {
				$opts[$key] = null;
				continue;
			}
			$ref = $this->fileRef($v, $userId, $opts[$key] ?? null);
			if ($key === 'watermark') {
				$position = (string)($v['position'] ?? 'br');
				$ref += [
					'position' => in_array($position, ['br', 'bl', 'tr', 'tl', 'c'], true) ? $position : 'br',
					'size' => max(5, min(60, (int)($v['size'] ?? 18))),
					'opacity' => max(10, min(100, (int)($v['opacity'] ?? 85))),
				];
			}
			$opts[$key] = $ref;
		}
		if (array_key_exists('index', $in)) {
			$idx = is_array($in['index']) ? $in['index'] : [];
			$opts['index'] = !empty($idx['enabled']) ? ['enabled' => true, 'title' => mb_substr(trim((string)($idx['title'] ?? '')), 0, 80)] : null;
		}
		if (array_key_exists('approvalStages', $in)) {
			$stages = $this->approvals->normalizeStages($channel, $in['approvalStages']);
			$opts['approvalStages'] = $stages !== [] ? $stages : null;
		}
		// Leseplan für {parascha}
		if (array_key_exists('parasha', $in)) {
			try {
				$plan = \OCA\TelegramPlaner\Schedule\Parasha::normalizePlan($in['parasha']);
			} catch (\InvalidArgumentException $e) {
				throw new ValidationException($e->getMessage());
			}
			$opts['parasha'] = $plan === ['mode' => 'diaspora'] ? null : $plan;
		}
		// Erster Tag der Zählung bis Schawuot
		if (array_key_exists('omerStart', $in)) {
			$start = trim((string)$in['omerStart']);
			if ($start !== '' && \OCA\TelegramPlaner\Schedule\CivilDate::parse($start) === null) {
				throw new ValidationException('Bitte für die Zählung ein gültiges Datum angeben.');
			}
			$opts['omerStart'] = $start !== '' ? $start : null;
		}
		// Neumond-Sichtung bestätigen
		if (array_key_exists('sighting', $in)) {
			$sg = is_array($in['sighting']) ? $in['sighting'] : [];
			if (!empty($sg['enabled']) && $this->locations->forChannel($channel->getId(), $channel->getUserId() ?: $userId) === null
				&& Location::fromValues($channel->getLatitude(), $channel->getLongitude()) === null) {
				throw new ValidationException('Für die Neumond-Sichtung braucht der Kanal einen Standort (Kanal-Einstellungen oder persönliche Einstellungen).');
			}
			$confirmers = [];
			foreach ((array)($sg['confirmers'] ?? []) as $uid) {
				$uid = trim((string)$uid);
				if ($uid !== '' && $this->userManager->userExists($uid)) {
					$confirmers[] = $uid;
				}
			}
			$opts['sighting'] = $sg === [] ? null : [
				'enabled' => !empty($sg['enabled']),
				'askMinutes' => max(0, min(180, (int)($sg['askMinutes'] ?? 30))),
				'maxEvenings' => max(1, min(3, (int)($sg['maxEvenings'] ?? 2))),
				'confirmers' => array_values(array_unique(array_slice($confirmers, 0, 20))),
			];
		}
		// Klicks auf Knöpfe zählen; die Adresse der Weiterleitung wird beim Einschalten im Browser ermittelt
		if (array_key_exists('clicks', $in)) {
			$enabled = is_array($in['clicks']) && !empty($in['clicks']['enabled']);
			$base = $enabled ? $this->links->currentBase() : null;
			if ($enabled && !LinkService::validBase((string)$base)) {
				throw new ValidationException('Die Adresse dieser Nextcloud konnte nicht ermittelt werden.');
			}
			$opts['clicks'] = $enabled ? ['enabled' => true, 'base' => $base] : null;
		}
		// Livestreams: Countdown, Erinnerungen, „Jetzt live“
		if (array_key_exists('livestream', $in)) {
			$opts['livestream'] = LivestreamService::normalize($in['livestream']);
		}
		// Feed für die Website
		if (array_key_exists('feed', $in)) {
			$opts['feed'] = $this->feeds->normalize($in['feed'], is_array($opts['feed'] ?? null) ? $opts['feed'] : null);
		}
		$channel->setOptionsArray($opts);
	}

	/**
	 * Datei aus den Nextcloud-Dateien merken (bleibt beim bisherigen Besitzer, wenn sie nicht geändert wurde).
	 *
	 * @throws ValidationException
	 */
	private function fileRef(array $v, string $userId, ?array $old): array {
		$fileId = !empty($v['fileId']) ? (int)$v['fileId'] : null;
		if ($old !== null && $fileId !== null && (int)($old['fileId'] ?? 0) === $fileId) {
			return ['owner' => $old['owner'], 'fileId' => $fileId, 'path' => $old['path'] ?? ($v['path'] ?? '')];
		}
		$folder = $this->rootFolder->getUserFolder($userId);
		$node = $fileId !== null ? $folder->getFirstNodeById($fileId) : null;
		if ($node === null && !empty($v['path'])) {
			try {
				$node = $folder->get(ltrim((string)$v['path'], '/'));
			} catch (\Throwable) {
				$node = null;
			}
		}
		if (!$node instanceof \OCP\Files\File) {
			throw new ValidationException('Die Datei „' . ($v['path'] ?? '') . '“ wurde nicht gefunden.');
		}
		return ['owner' => $userId, 'fileId' => $node->getId(), 'path' => '/' . ltrim((string)$folder->getRelativePath($node->getPath()), '/')];
	}

	public function location(Channel $channel): ?Location {
		return Location::fromValues($channel->getLatitude(), $channel->getLongitude(), (string)$channel->getLocationName());
	}

	private function decorate(Channel $channel, string $userId): Channel {
		$role = $this->access->roleFor($channel, $userId);
		$isOwner = $role === AccessService::OWNER;
		$extra = [
			'role' => $role,
			'isOwner' => $isOwner,
			'ownerName' => $this->access->displayName($channel->getUserId()),
			'tokenHint' => '',
			'shares' => [],
			'teamSize' => 0,
			'feedUrls' => null,
		];
		$shares = $this->shares->findByChannel($channel->getId());
		$extra['teamSize'] = count($shares);
		if ($isOwner) {
			try {
				$token = $this->getToken($channel);
				[$botId] = explode(':', $token, 2) + [''];
				$extra['tokenHint'] = $botId . ':…' . substr($token, -4);
			} catch (\Throwable) {
				$extra['tokenHint'] = '';
			}
			$extra['shares'] = array_map(fn (Share $s) => [
				'type' => $s->getShareType(),
				'with' => $s->getShareWith(),
				'name' => $s->getShareType() === Share::TYPE_USER
					? $this->access->displayName($s->getShareWith())
					: $this->access->groupName($s->getShareWith()),
				'role' => $s->getRole(),
			], $shares);
		}
		if ($isOwner || $role === AccessService::MODERATOR) {
			$extra['feedUrls'] = $this->feeds->urls($channel);
		}
		$channel->setExtra($extra);
		return $channel;
	}
}
