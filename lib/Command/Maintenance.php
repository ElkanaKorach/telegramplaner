<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Command;

use OCA\TelegramPlaner\Service\MaintenanceService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Maintenance extends Command {
	public function __construct(
		private MaintenanceService $maintenance,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('telegramplaner:maintenance')
			->setDescription('Bot-Nachrichten lesen, geplante Aktionen ausführen; mit --hourly auch Sicherung und Prüfungen')
			->addOption('hourly', null, InputOption::VALUE_NONE, 'Stündliche Aufgaben ausführen')
			->addOption('daily', null, InputOption::VALUE_NONE, 'Tägliche Aufgaben (Kanal-Prüfung, Papierkorb) jetzt ausführen');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$stats = $this->maintenance->minute();
		$output->writeln(sprintf('Bot-Nachrichten: %d, Aktionen: %d', $stats['updates'], $stats['actions']));
		if ($input->getOption('hourly') || $input->getOption('daily')) {
			$h = $this->maintenance->hourly((bool)$input->getOption('daily'));
			$output->writeln('Sicherung: ' . ($h['backup'] ?? 'nicht fällig') . ', geprüfte Posts: ' . $h['checked'] . ($h['daily'] ? ', tägliche Aufgaben erledigt' : ''));
		}
		return 0;
	}
}
