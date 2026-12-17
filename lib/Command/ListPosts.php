<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Command;

use OCA\TelegramPlaner\Db\PostMapper;
use OCA\TelegramPlaner\Service\PostService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ telegramplaner:list – Übersicht aller geplanten Posts.
 */
class ListPosts extends Command {
	public function __construct(
		private PostMapper $mapper,
		private PostService $posts,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('telegramplaner:list')
			->setDescription('Listet geplante Telegram-Posts mit nächstem Termin')
			->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'Nur Posts dieses Benutzers');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$user = $input->getOption('user');
		$list = $user ? $this->mapper->findAllForUser((string)$user) : $this->mapper->findAll();
		$table = new Table($output);
		$table->setHeaders(['ID', 'Benutzer', 'Titel', 'Status', 'Zeitplan', 'Nächster Termin', 'Gesendet']);
		foreach ($list as $post) {
			$this->posts->decorate($post);
			$data = $post->jsonSerialize();
			$table->addRow([
				$post->getId(),
				$post->getUserId(),
				mb_strimwidth($post->getTitle(), 0, 40, '…'),
				$data['state'],
				mb_strimwidth($data['scheduleSummary'], 0, 60, '…'),
				$post->getNextRun() !== null
					? (new \DateTimeImmutable('@' . $post->getNextRun()))->setTimezone(new \DateTimeZone($post->getScheduleArray()['timezone'] ?? 'UTC'))->format('Y-m-d H:i T')
					: '–',
				$post->getRunCount(),
			]);
		}
		$table->render();
		return 0;
	}
}
