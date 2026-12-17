<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Command;

use OCA\TelegramPlaner\Service\ChannelService;
use OCA\TelegramPlaner\Service\NotFoundException;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ telegramplaner:transfer-channel <kanal-id> <benutzer> – Eigentum eines Kanals übertragen.
 */
class TransferChannel extends Command {
	public function __construct(
		private ChannelService $channels,
		private IUserManager $userManager,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('telegramplaner:transfer-channel')
			->setDescription('Überträgt einen Kanal samt Team und Posts an einen anderen Benutzer')
			->addArgument('channel', InputArgument::REQUIRED, 'ID des Kanals')
			->addArgument('user', InputArgument::REQUIRED, 'Benutzer-ID des neuen Eigentümers')
			->addOption('keep', null, InputOption::VALUE_NONE, 'Bisherigen Eigentümer mit der Rolle „Freigeben“ im Team behalten');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$newOwner = (string)$input->getArgument('user');
		if (!$this->userManager->userExists($newOwner)) {
			$output->writeln('<error>Benutzer ' . $newOwner . ' existiert nicht.</error>');
			return 1;
		}
		try {
			$channel = $this->channels->getById((int)$input->getArgument('channel'));
		} catch (NotFoundException) {
			$output->writeln('<error>Kanal nicht gefunden.</error>');
			return 1;
		}
		$old = $channel->getUserId();
		$this->channels->reassignOwner($channel, $newOwner, $input->getOption('keep') && $old !== $newOwner ? $old : null);
		$output->writeln(sprintf('Kanal „%s“ gehört jetzt %s (vorher %s).', $channel->getName(), $newOwner, $old));
		return 0;
	}
}
