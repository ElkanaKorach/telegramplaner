<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\AppInfo;

use OCA\TelegramPlaner\Listener\GroupDeletedListener;
use OCA\TelegramPlaner\Listener\LoadFilesScriptsListener;
use OCA\TelegramPlaner\Listener\UserDeletedListener;
use OCA\TelegramPlaner\Notification\Notifier;
use OCA\TelegramPlaner\Search\SentPostProvider;
use OCA\TelegramPlaner\SetupCheck\AppFolderCheck;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'telegramplaner';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerNotifierService(Notifier::class);
		$context->registerSetupCheck(AppFolderCheck::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, GroupDeletedListener::class);
		$context->registerSearchProvider(SentPostProvider::class);
		// Dateien-App: Aktion „Als Telegram-Post planen“ (Klasse gibt es nur, wenn die App aktiv ist)
		if (class_exists('OCA\Files\Event\LoadAdditionalScriptsEvent')) {
			$context->registerEventListener('OCA\Files\Event\LoadAdditionalScriptsEvent', LoadFilesScriptsListener::class);
		}
	}

	public function boot(IBootContext $context): void {
	}
}
