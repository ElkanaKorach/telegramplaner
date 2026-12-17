<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\BackgroundJob;

use OCA\TelegramPlaner\Service\MaintenanceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Jede Minute: Antworten an die Bots (Freigabe per Knopf, Umfragen), Löschen, Countdown-Aktualisierung.
 */
class MaintenanceJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private MaintenanceService $maintenance,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		$this->maintenance->minute();
	}
}
