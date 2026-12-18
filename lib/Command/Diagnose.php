<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Command;

use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Service\DispatchHealth;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ telegramplaner:diagnose – warum wird nicht gesendet?
 */
class Diagnose extends Command {
	public function __construct(
		private DispatchHealth $health,
		private PostMapper $posts,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('telegramplaner:diagnose')
			->setDescription('Prüft, ob der Versand läuft, und zeigt fällige Posts')
			->addOption('repair', null, InputOption::VALUE_NONE, 'Hängenden Versand-Job bzw. hängende Sperre freigeben');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('repair')) {
			$done = $this->health->repair();
			$this->health->clearCrash();
			$output->writeln($done === [] ? 'Nichts zu reparieren.' : implode("\n", $done));
		}
		$s = $this->health->status();
		$fmt = static fn (?int $ts) => $ts ? date('d.m.Y H:i:s', $ts) : '–';
		$output->writeln('Hintergrundjobs: ' . $s['cron']['mode'] . ', letzter Lauf ' . $fmt($s['cron']['lastRun'] ?: null));
		$output->writeln('Versand-Job: ' . ($s['job'] === null ? 'fehlt' : 'zuletzt ' . $fmt($s['job']['lastRun'])
			. ($s['job']['reservedAt'] ? ', reserviert seit ' . $fmt($s['job']['reservedAt']) : '')));
		$output->writeln('Versandsperre: ' . ($s['lockSince'] ? 'belegt seit ' . $fmt($s['lockSince']) : 'frei'));
		$output->writeln('PHP memory_limit: ' . $s['memoryLimit']);
		$output->writeln('Überfällige Posts: ' . $s['overdue']);
		foreach ($s['problems'] as $p) {
			$output->writeln('<error>Problem:</error> ' . $p);
		}
		foreach ($s['notices'] as $n) {
			$output->writeln('<comment>Hinweis:</comment> ' . $n);
		}
		$due = $this->posts->findDue(time() + 3600, 20);
		if ($due !== []) {
			$output->writeln('');
			$output->writeln('Fällig oder in der nächsten Stunde:');
			foreach ($due as $p) {
				$output->writeln(sprintf('  #%d  %s  %s  %s%s', $p->getId(), $fmt($p->getNextRun()), $p->getTitle(),
					$p->getLastStatus() ?? '', $p->getLastError() ? ' – ' . mb_substr((string)$p->getLastError(), 0, 120) : ''));
			}
		}
		if ($s['ok']) {
			$output->writeln('<info>Der Versand läuft.</info>');
			return 0;
		}
		return 1;
	}
}
