<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\Share;
use OCA\TelegramPlaner\Db\ShareMapper;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Rollen im Team eines Kanals.
 *
 *  editor     „Mitarbeit“: Posts anlegen und bearbeiten (bei Freigabepflicht wartend), eigene löschen
 *  moderator  „Freigeben“: zusätzlich freigeben/ablehnen, alle Posts löschen, sofort senden, Testnachricht
 *  owner      Eigentümer: zusätzlich Token, Team, Einstellungen, Löschen und Übertragen des Kanals
 */
class AccessService {
	public const EDITOR = 'editor';
	public const MODERATOR = 'moderator';
	public const OWNER = 'owner';
	public const SHARE_ROLES = [self::EDITOR, self::MODERATOR];

	private const RANK = [self::EDITOR => 1, self::MODERATOR => 2, self::OWNER => 3];

	/** @var array<string, array<int,string>> */
	private array $roleCache = [];
	/** @var array<string,string> */
	private array $nameCache = [];

	public function __construct(
		private ChannelMapper $channels,
		private ShareMapper $shares,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
	) {
	}

	public static function atLeast(?string $role, string $minimum): bool {
		return $role !== null && self::RANK[$role] >= self::RANK[$minimum];
	}

	/**
	 * Kanal-ID => Rolle für alle Kanäle, die ein Benutzer sehen darf.
	 *
	 * @return array<int,string>
	 */
	public function rolesFor(string $userId): array {
		if (isset($this->roleCache[$userId])) {
			return $this->roleCache[$userId];
		}
		$roles = [];
		$user = $this->userManager->get($userId);
		$groupIds = $user !== null ? $this->groupManager->getUserGroupIds($user) : [];
		foreach ($this->shares->findForRecipient($userId, $groupIds) as $share) {
			$role = in_array($share->getRole(), self::SHARE_ROLES, true) ? $share->getRole() : self::EDITOR;
			$current = $roles[$share->getChannelId()] ?? null;
			if ($current === null || self::RANK[$role] > self::RANK[$current]) {
				$roles[$share->getChannelId()] = $role;
			}
		}
		foreach ($this->channels->findAllForUser($userId) as $owned) {
			$roles[$owned->getId()] = self::OWNER;
		}
		return $this->roleCache[$userId] = $roles;
	}

	public function roleFor(Channel $channel, string $userId): ?string {
		if ($channel->getUserId() === $userId) {
			return self::OWNER;
		}
		return $this->rolesFor($userId)[$channel->getId()] ?? null;
	}

	/**
	 * @return int[]
	 */
	public function channelIds(string $userId): array {
		return array_keys($this->rolesFor($userId));
	}

	/**
	 * @throws NotFoundException wenn der Benutzer den Kanal nicht sehen darf
	 * @throws ValidationException wenn die Rolle nicht ausreicht
	 */
	public function require(Channel $channel, string $userId, string $minimum, string $message): string {
		$role = $this->roleFor($channel, $userId);
		if ($role === null) {
			throw new NotFoundException('Kanal nicht gefunden.');
		}
		if (!self::atLeast($role, $minimum)) {
			throw new ValidationException($message);
		}
		return $role;
	}

	/**
	 * Alle Benutzer mit mindestens dieser Rolle (Eigentümer, direkte Freigaben, Gruppenmitglieder).
	 *
	 * @return string[]
	 */
	public function usersWithRole(Channel $channel, string $minimum): array {
		$users = [$channel->getUserId() => true];
		foreach ($this->shares->findByChannel($channel->getId()) as $share) {
			if (!self::atLeast($share->getRole(), $minimum)) {
				continue;
			}
			if ($share->getShareType() === Share::TYPE_USER) {
				$users[$share->getShareWith()] = true;
			} else {
				$group = $this->groupManager->get($share->getShareWith());
				if ($group !== null) {
					foreach ($group->getUsers() as $member) {
						$users[$member->getUID()] = true;
					}
				}
			}
		}
		return array_values(array_filter(array_keys($users), fn (string $uid) => $this->userManager->userExists($uid)));
	}

	public function displayName(?string $userId): string {
		if ($userId === null || $userId === '') {
			return '';
		}
		if (!isset($this->nameCache[$userId])) {
			$this->nameCache[$userId] = $this->userManager->getDisplayName($userId) ?? ($userId . ' (gelöscht)');
		}
		return $this->nameCache[$userId];
	}

	public function groupName(string $groupId): string {
		$group = $this->groupManager->get($groupId);
		return $group !== null ? $group->getDisplayName() : $groupId . ' (gelöscht)';
	}

	public function invalidate(): void {
		$this->roleCache = [];
	}
}
