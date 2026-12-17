<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Listener;

use OCA\TelegramPlaner\Db\Share;
use OCA\TelegramPlaner\Db\ShareMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;

/**
 * Entfernt Kanal-Freigaben an eine gelöschte Gruppe.
 *
 * @template-implements IEventListener<GroupDeletedEvent>
 */
class GroupDeletedListener implements IEventListener {
	public function __construct(
		private ShareMapper $shares,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof GroupDeletedEvent) {
			$this->shares->deleteRecipient(Share::TYPE_GROUP, $event->getGroup()->getGID());
		}
	}
}
