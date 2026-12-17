<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Command;

use OCA\TelegramPlaner\Service\DispatchService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ telegramplaner:dispatch – fällige Posts sofort senden.
 * Für minutengenauen Versand per System-Cron jede Minute aufrufen.
 */
class Dispatch extends Command {
	public function __construct(
		private DispatchService $dispatcher,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('telegramplaner:dispatch')
			->setDescription('Sendet alle fälligen Telegram-Posts');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$stats = $this->dispatcher->runDue();
		if ($stats['locked']) {
			$output->writeln('<comment>Ein anderer Versandvorgang läuft gerade.</comment>');
			return 0;
		}
		$output->writeln(sprintf(
			'Gesendet: %d, fehlgeschlagen: %d, erneut geplant: %d, verpasst: %d',
			$stats['sent'], $stats['failed'], $stats['retry'], $stats['skipped']
		));
		return $stats['failed'] > 0 ? 1 : 0;
	}
}
