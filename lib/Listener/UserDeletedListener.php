<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Listener;

use OCA\TelegramPlaner\Db\ChannelMapper;
use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Db\Share;
use OCA\TelegramPlaner\Db\ShareMapper;
use OCA\TelegramPlaner\Service\AccessService;
use OCA\TelegramPlaner\Service\ChannelService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * Wird ein Benutzer gelöscht:
 * - Kanäle mit Team gehen an die nächste Person mit Freigaberecht (sonst an ein anderes Teammitglied),
 * - Kanäle ohne Team werden mit ihren Posts und ihrem Verlauf gelöscht,
 * - Freigaben an den Benutzer werden entfernt,
 * - Telegram-Verbindungen und eigene Orte der Person werden gelöscht.
 * Posts, die er in fremden Kanälen angelegt hat, bleiben beim Team.
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private PostMapper $posts,
		private ChannelMapper $channels,
		private ShareMapper $shares,
		private LogEntryMapper $log,
		private ChannelService $channelService,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private LoggerInterface $logger,
		private \OCA\TelegramPlaner\Db\Store $store,
		private \OCA\TelegramPlaner\Service\AgentKeyService $agentKeys,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		$this->shares->deleteRecipient(Share::TYPE_USER, $uid);
		// Telegram-Verbindung, eigene Orte und Anwesenheit gehören nur dieser Person
		foreach (['tgp_tg_links', 'tgp_places', 'tgp_editing'] as $table) {
			$this->store->delete($table, ['user_id' => $uid]);
		}
		// Agenten-Zugänge handeln im Namen der Person und enden mit ihr
		$this->agentKeys->deleteForUser($uid);

		foreach ($this->channels->findAllForUser($uid) as $channel) {
			$successor = $this->successor($channel->getId(), $uid);
			if ($successor !== null) {
				$this->channelService->reassignOwner($channel, $successor, null);
				$this->logger->info(sprintf('Telegram-Planer: Kanal „%s“ von %s an %s übergeben', $channel->getName(), $uid, $successor), ['app' => 'telegramplaner']);
				continue;
			}
			$this->posts->deleteByChannel($channel->getId());
			$this->log->deleteForChannels([$channel->getId()]);
			$this->shares->deleteByChannel($channel->getId());
			$this->channelService->purgeChannelData($channel->getId());
			$this->channels->delete($channel);
		}
	}

	private function successor(int $channelId, string $deleted): ?string {
		$shares = $this->shares->findByChannel($channelId);
		foreach ([AccessService::MODERATOR, AccessService::EDITOR] as $role) {
			foreach ([Share::TYPE_USER, Share::TYPE_GROUP] as $type) {
				foreach ($shares as $share) {
					if ($share->getRole() !== $role || $share->getShareType() !== $type) {
						continue;
					}
					if ($type === Share::TYPE_USER) {
						if ($share->getShareWith() !== $deleted && $this->userManager->userExists($share->getShareWith())) {
							return $share->getShareWith();
						}
						continue;
					}
					$group = $this->groupManager->get($share->getShareWith());
					foreach ($group?->getUsers() ?? [] as $member) {
						if ($member->getUID() !== $deleted) {
							return $member->getUID();
						}
					}
				}
			}
		}
		return null;
	}
}
