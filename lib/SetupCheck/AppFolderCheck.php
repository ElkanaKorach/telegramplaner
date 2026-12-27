<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\SetupCheck;

use OCA\TelegramPlaner\Service\SelfUpdateService;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Warnt in „Sicherheits- & Einrichtungswarnungen“, wenn alte Kopien des Telegram-Planers oder Teile des
 * App-Ordners root gehören: Der Nextcloud-Updater bricht dann bei „Check for write permissions“ ab.
 */
class AppFolderCheck implements ISetupCheck {
	public function __construct(
		private SelfUpdateService $updater,
	) {
	}

	public function getCategory(): string {
		return 'system';
	}

	public function getName(): string {
		return 'Telegram-Planer: App-Ordner';
	}

	public function run(): SetupResult {
		try {
			// ohne Abfrage bei GitHub: nur Ordner und Rechte
			$problems = $this->updater->status()['problems'];
		} catch (\Throwable) {
			return SetupResult::success();
		}
		return $problems === [] ? SetupResult::success('Der Webserver darf den App-Ordner ändern; Updates sind möglich.')
			: SetupResult::warning(implode(' ', $problems));
	}
}
