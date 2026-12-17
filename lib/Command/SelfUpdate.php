<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Command;

use OCA\TelegramPlaner\Service\SelfUpdateService;
use OCA\TelegramPlaner\Service\ValidationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SelfUpdate extends Command {
	public function __construct(
		private SelfUpdateService $updater,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('telegramplaner:update')
			->setDescription('Den Telegram-Planer auf das neueste Release aus GitHub aktualisieren')
			->addOption('check', null, InputOption::VALUE_NONE, 'Nur nachsehen, ob es eine neue Version gibt');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$status = $this->updater->status(true);
			foreach ($status['problems'] as $problem) {
				$output->writeln('<error>' . $problem . '</error>');
			}
			if ($status['latest'] === null) {
				return 1;
			}
			if ($status['checkFailed']) {
				$output->writeln('Zuletzt bekannter Stand:');
			}
			$latest = $status['latest']['version'] ?? '?';
			$output->writeln('Installiert: ' . $status['installed'] . ', neueste Version auf GitHub: ' . $latest);
			if (!$status['available']) {
				$output->writeln('Der Telegram-Planer ist auf dem neuesten Stand.');
				return 0;
			}
			if ($input->getOption('check')) {
				$output->writeln('Update verfügbar. Installieren mit: occ telegramplaner:update');
				return 0;
			}
			$result = $this->updater->update('occ');
			$output->writeln('<info>Aktualisiert von ' . $result['from'] . ' auf ' . $result['to'] . '.</info>');
			return 0;
		} catch (ValidationException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
	}
}
