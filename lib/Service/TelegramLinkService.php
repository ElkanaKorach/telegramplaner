<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\Store;
use OCP\Security\ISecureRandom;

/**
 * Verbindung zwischen Nextcloud-Konto und Telegram-Chat mit einem Bot (für Hinweise und Freigabe per Knopf).
 * Verbunden wird über einen Startlink: t.me/<bot>?start=<code>.
 */
class TelegramLinkService {
	private const TABLE = 'tgp_tg_links';
	private const CODE_TTL = 3600;

	public function __construct(
		private Store $store,
		private ChannelMapper $channelMapper,
		private ChannelService $channels,
		private AccessService $access,
		private ISecureRandom $random,
	) {
	}

	public static function botId(string $token): string {
		return explode(':', $token, 2)[0];
	}

	/**
	 * Alle Bots der Kanäle.
	 *
	 * @return array<string,array{token:string,username:string,channelIds:int[]}>
	 */
	public function bots(?array $onlyChannelIds = null): array {
		$bots = [];
		foreach ($this->channelMapper->findAllChannels() as $channel) {
			if ($onlyChannelIds !== null && !in_array($channel->getId(), $onlyChannelIds, true)) {
				continue;
			}
			try {
				$token = $this->channels->getToken($channel);
			} catch (\Throwable) {
				continue;
			}
			$id = self::botId($token);
			$bots[$id] ??= ['token' => $token, 'username' => (string)$channel->getBotUsername(), 'channelIds' => []];
			$bots[$id]['channelIds'][] = $channel->getId();
			if ($bots[$id]['username'] === '' && $channel->getBotUsername()) {
				$bots[$id]['username'] = (string)$channel->getBotUsername();
			}
		}
		return $bots;
	}

	/**
	 * Bots, über die der Benutzer Hinweise bekommen kann, mit Verbindungsstatus.
	 */
	public function forUser(string $userId): array {
		$out = [];
		$channelNames = [];
		foreach ($this->channels->list($userId) as $c) {
			$channelNames[$c->getId()] = $c->getName();
		}
		foreach ($this->bots(array_keys($channelNames)) as $botId => $bot) {
			$link = $this->store->one(self::TABLE, ['user_id' => $userId, 'bot_id' => (string)$botId, 'chat_id' => ['notnull', null]]);
			$out[] = [
				'botId' => (string)$botId,
				'username' => $bot['username'],
				'channels' => array_values(array_map(static fn ($id) => $channelNames[$id], $bot['channelIds'])),
				'linked' => $link !== null,
				'telegramName' => $link['username'] ?? null,
				'linkedAt' => $link !== null ? (int)$link['created_at'] : null,
			];
		}
		return $out;
	}

	/**
	 * Startlink erzeugen.
	 *
	 * @throws ValidationException
	 */
	public function createCode(string $userId, string $botId): array {
		$bot = null;
		foreach ($this->forUser($userId) as $b) {
			if ($b['botId'] === $botId) {
				$bot = $b;
			}
		}
		if ($bot === null || $bot['username'] === '') {
			throw new ValidationException('Dieser Bot gehört zu keinem deiner Kanäle oder sein Name ist unbekannt. Bitte im Kanal „Verbindung prüfen“.');
		}
		$this->store->delete(self::TABLE, ['user_id' => $userId, 'bot_id' => $botId, 'chat_id' => null]);
		$code = $this->random->generate(24, ISecureRandom::CHAR_ALPHANUMERIC);
		$this->store->insert(self::TABLE, [
			'user_id' => $userId,
			'bot_id' => $botId,
			'code' => $code,
			'code_expires' => time() + self::CODE_TTL,
			'created_at' => time(),
		]);
		return ['url' => 'https://t.me/' . $bot['username'] . '?start=' . $code, 'expires' => time() + self::CODE_TTL];
	}

	/**
	 * /start <code> aus Telegram.
	 *
	 * @return string|null verbundener Benutzer
	 */
	public function confirm(string $botId, string $code, string $chatId, string $username): ?string {
		$row = $this->store->one(self::TABLE, ['bot_id' => $botId, 'code' => $code]);
		if ($row === null || (int)$row['code_expires'] < time()) {
			return null;
		}
		$userId = (string)$row['user_id'];
		// Ein Telegram-Chat gehört genau einem Konto, ein Konto hat je Bot einen Chat
		$this->store->delete(self::TABLE, ['bot_id' => $botId, 'chat_id' => $chatId]);
		$this->store->delete(self::TABLE, ['bot_id' => $botId, 'user_id' => $userId, 'chat_id' => ['notnull', null]]);
		$this->store->update(self::TABLE, ['id' => (int)$row['id']], [
			'chat_id' => $chatId,
			'username' => mb_substr($username, 0, 64),
			'code' => null,
			'code_expires' => null,
			'created_at' => time(),
		]);
		return $userId;
	}

	public function unlink(string $userId, string $botId): void {
		$this->store->delete(self::TABLE, ['user_id' => $userId, 'bot_id' => $botId]);
	}

	public function unlinkChat(string $botId, string $chatId): ?string {
		$row = $this->store->one(self::TABLE, ['bot_id' => $botId, 'chat_id' => $chatId]);
		$this->store->delete(self::TABLE, ['bot_id' => $botId, 'chat_id' => $chatId]);
		return $row['user_id'] ?? null;
	}

	public function userForChat(string $botId, string $chatId): ?string {
		$row = $this->store->one(self::TABLE, ['bot_id' => $botId, 'chat_id' => $chatId]);
		return $row !== null ? (string)$row['user_id'] : null;
	}

	/**
	 * @param string[] $userIds
	 * @return array<string,string> Benutzer => Chat
	 */
	public function chatsFor(array $userIds, string $botId): array {
		if ($userIds === []) {
			return [];
		}
		$out = [];
		foreach ($this->store->select(self::TABLE, ['bot_id' => $botId, 'user_id' => ['in', array_values(array_unique($userIds))], 'chat_id' => ['notnull', null]]) as $r) {
			$out[(string)$r['user_id']] = (string)$r['chat_id'];
		}
		return $out;
	}

	public function deleteUser(string $userId): void {
		$this->store->delete(self::TABLE, ['user_id' => $userId]);
	}
}
