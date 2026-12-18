<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\BackgroundJob;

use OCA\TelegramPlaner\Service\DispatchHealth;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Alle 5 Minuten: Ist der Versand nach einem harten Abbruch (Neustart, Speichermangel, abgebrochener Prozess)
 * hängen geblieben? Dann sofort freigeben, statt 12 Stunden auf Nextcloud zu warten.
 */
class WatchdogJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private DispatchHealth $health,
	) {
		parent::__construct($time);
		$this->setInterval(300);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		$this->health->repair();
	}
}
