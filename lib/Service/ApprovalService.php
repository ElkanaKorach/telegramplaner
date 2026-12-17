<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Service;

use OCA\TelegramPlaner\Db\Channel;
use OCA\TelegramPlaner\Db\Post;
use OCA\TelegramPlaner\Db\Share;
use OCA\TelegramPlaner\Db\ShareMapper;
use OCA\TelegramPlaner\Db\Store;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Freigabe in einer oder mehreren Stufen (z. B. „Inhaltliche Prüfung“, dann „Vorstand“).
 * Ohne Stufen dürfen alle mit Freigaberecht freigeben. Der Eigentümer darf jede Stufe freigeben.
 */
class ApprovalService {
	private const TABLE = 'tgp_approvals';

	public function __construct(
		private Store $store,
		private AccessService $access,
		private ShareMapper $shares,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private AgentContext $agentContext,
	) {
	}

	/**
	 * @return array<array{name:string,members:array<array{type:string,with:string}>}>
	 */
	public function stages(Channel $channel): array {
		$stages = $channel->option('approvalStages');
		return is_array($stages) ? array_values($stages) : [];
	}

	public function stageCount(Channel $channel): int {
		return max(1, count($this->stages($channel)));
	}

	public function stageName(Channel $channel, int $stage): string {
		$stages = $this->stages($channel);
		return $stages === [] ? 'Freigabe' : (string)($stages[$stage]['name'] ?? ('Stufe ' . ($stage + 1)));
	}

	public function currentStage(Post $post): int {
		return max(0, (int)($post->getApprovalStage() ?? 0));
	}

	/**
	 * Personen, die die Stufe freigeben dürfen (ohne Stufen: alle mit Freigaberecht).
	 *
	 * @return string[]
	 */
	public function stageMembers(Channel $channel, int $stage): array {
		$stages = $this->stages($channel);
		if ($stages === []) {
			return $this->access->usersWithRole($channel, AccessService::MODERATOR);
		}
		$users = [$channel->getUserId() => true];
		foreach ((array)($stages[$stage]['members'] ?? []) as $m) {
			if (($m['type'] ?? '') === Share::TYPE_USER) {
				$users[(string)$m['with']] = true;
			} elseif (($m['type'] ?? '') === Share::TYPE_GROUP) {
				$group = $this->groupManager->get((string)$m['with']);
				foreach ($group?->getUsers() ?? [] as $u) {
					$users[$u->getUID()] = true;
				}
			}
		}
		return array_values(array_filter(array_keys($users), fn ($uid) => $this->userManager->userExists($uid)));
	}

	public function isStageMember(Channel $channel, int $stage, string $userId): bool {
		if ($channel->getUserId() === $userId) {
			return true;
		}
		if ($this->stages($channel) === []) {
			return AccessService::atLeast($this->access->roleFor($channel, $userId), AccessService::MODERATOR);
		}
		return in_array($userId, $this->stageMembers($channel, $stage), true);
	}

	public function canApprove(Post $post, Channel $channel, string $userId): bool {
		return (bool)$channel->getRequireApproval()
			&& $post->getApproval() === Post::PENDING
			&& $this->isStageMember($channel, $this->currentStage($post), $userId);
	}

	/**
	 * Nach einer Änderung: Stufen von vorn; wer selbst Stufen freigeben darf, erledigt sie gleich mit.
	 */
	public function afterChange(Post $post, Channel $channel, string $userId): void {
		$this->store->delete(self::TABLE, ['post_id' => (int)$post->getId()]);
		if (!$channel->getRequireApproval()) {
			$this->setApproved($post, null);
			return;
		}
		if ($this->agentContext->active()) {
			// Ein Agent gibt nie frei – auch nicht, wenn die Person dahinter freigeben dürfte
			$post->setApproval(Post::PENDING);
			$post->setApprovalStage(0);
			$post->setApprovedBy(null);
			$post->setApprovedAt(null);
			return;
		}
		if ($channel->getUserId() === $userId) {
			$this->setApproved($post, $userId);
			return;
		}
		$count = $this->stageCount($channel);
		$stage = 0;
		while ($stage < $count && $this->isStageMember($channel, $stage, $userId)) {
			$stage++;
		}
		if ($stage >= $count) {
			$this->setApproved($post, $userId);
			return;
		}
		$post->setApproval(Post::PENDING);
		$post->setApprovalStage($stage);
		$post->setApprovedBy(null);
		$post->setApprovedAt(null);
	}

	/**
	 * Eine Stufe freigeben.
	 *
	 * @return bool true, wenn der Post damit vollständig freigegeben ist
	 */
	public function approveStage(Post $post, Channel $channel, string $userId): bool {
		$stage = $this->currentStage($post);
		$this->store->insert(self::TABLE, [
			'post_id' => (int)$post->getId(),
			'stage' => $stage,
			'user_id' => $userId,
			'created_at' => time(),
		]);
		if ($stage + 1 >= $this->stageCount($channel)) {
			$this->setApproved($post, $userId);
			return true;
		}
		$post->setApprovalStage($stage + 1);
		return false;
	}

	/**
	 * Bisherige Freigaben dieses Durchgangs.
	 */
	public function history(Post $post, ?Channel $channel): array {
		$out = [];
		foreach ($this->store->select(self::TABLE, ['post_id' => (int)$post->getId()], ['created_at' => 'ASC']) as $r) {
			$stage = (int)$r['stage'];
			$out[] = [
				'stage' => $stage,
				'stageName' => $channel !== null ? $this->stageName($channel, $stage) : '',
				'userId' => $r['user_id'],
				'name' => $this->access->displayName($r['user_id']),
				'at' => (int)$r['created_at'],
			];
		}
		return $out;
	}

	public function clear(int $postId): void {
		$this->store->delete(self::TABLE, ['post_id' => $postId]);
	}

	/**
	 * Stufen prüfen: Mitglieder müssen im Team das Freigaberecht haben.
	 *
	 * @throws ValidationException
	 */
	public function normalizeStages(Channel $channel, mixed $input): array {
		if (!is_array($input) || $input === []) {
			return [];
		}
		if (count($input) > 5) {
			throw new ValidationException('Höchstens fünf Freigabestufen.');
		}
		$allowedUsers = array_flip($this->access->usersWithRole($channel, AccessService::MODERATOR));
		$allowedGroups = [];
		foreach ($this->shares->findByChannel($channel->getId()) as $share) {
			if ($share->getShareType() === Share::TYPE_GROUP && AccessService::atLeast($share->getRole(), AccessService::MODERATOR)) {
				$allowedGroups[$share->getShareWith()] = true;
			}
		}
		$out = [];
		foreach (array_values($input) as $i => $stage) {
			$name = trim((string)($stage['name'] ?? ''));
			if ($name === '') {
				$name = 'Stufe ' . ($i + 1);
			}
			$members = [];
			foreach ((array)($stage['members'] ?? []) as $m) {
				$type = (string)($m['type'] ?? '');
				$with = (string)($m['with'] ?? '');
				if ($type === Share::TYPE_USER && isset($allowedUsers[$with])) {
					$members[] = ['type' => $type, 'with' => $with];
				} elseif ($type === Share::TYPE_GROUP && isset($allowedGroups[$with])) {
					$members[] = ['type' => $type, 'with' => $with];
				} else {
					throw new ValidationException('In Freigabestufen können nur Personen und Gruppen mit der Rolle „Freigeben“ stehen.');
				}
			}
			if ($members === []) {
				throw new ValidationException('Die Stufe „' . $name . '“ braucht mindestens eine Person oder Gruppe.');
			}
			$out[] = ['name' => mb_substr($name, 0, 60), 'members' => $members];
		}
		return $out;
	}

	private function setApproved(Post $post, ?string $userId): void {
		$post->setApproval(Post::APPROVED);
		$post->setApprovalStage(null);
		$post->setApprovedBy($userId);
		$post->setApprovedAt($userId !== null ? time() : null);
		$post->setReviewNote(null);
	}
}
