<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Listener;

use OCA\TelegramPlaner\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Lädt in der Dateien-App die Aktion „Als Telegram-Post planen“.
 *
 * @template-implements IEventListener<Event>
 */
class LoadFilesScriptsListener implements IEventListener {
	public function handle(Event $event): void {
		Util::addScript(Application::APP_ID, Application::APP_ID . '-files');
	}
}
