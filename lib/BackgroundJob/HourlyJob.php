<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\BackgroundJob;

use OCA\TelegramPlaner\Service\MaintenanceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Stündlich: Sicherung, Prüfung vor dem Senden; täglich: Kanal-Prüfung, Papierkorb leeren.
 */
class HourlyJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private MaintenanceService $maintenance,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		$this->maintenance->hourly();
	}
}
