<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\BackgroundJob;

use OCA\TelegramPlaner\Db\LogEntryMapper;
use OCA\TelegramPlaner\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Löscht alte Einträge aus dem Versandverlauf.
 */
class CleanupJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private LogEntryMapper $log,
		private SettingsService $settings,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		$this->log->deleteOlderThan(time() - $this->settings->getLogRetentionDays() * 86400);
	}
}
