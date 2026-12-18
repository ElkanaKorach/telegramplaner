<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\BackgroundJob;

use OCA\TelegramPlaner\Service\DispatchService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Prüft bei jedem Cron-Lauf, ob Posts fällig sind.
 */
class DispatchJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private DispatchService $dispatcher,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		$stats = $this->dispatcher->runDue(null, $this);
		if ($stats['sent'] + $stats['failed'] + $stats['retry'] + $stats['skipped'] > 0) {
			$this->logger->info(sprintf(
				'Telegram-Planer: %d gesendet, %d fehlgeschlagen, %d erneut geplant, %d verpasst',
				$stats['sent'], $stats['failed'], $stats['retry'], $stats['skipped']
			), ['app' => 'telegramplaner']);
		}
	}
}
