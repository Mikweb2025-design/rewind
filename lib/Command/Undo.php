<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Command;

use OCA\Rewind\Service\RewindService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Undo extends Command {
	public function __construct(private RewindService $rewind, private IUserManager $users) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rewind:undo')->setDescription('Undo a rewind (operation id from rewind:restore or rewind:status)')
			->addArgument('user', InputArgument::REQUIRED, 'account')
			->addArgument('op', InputArgument::REQUIRED, 'operation id');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		$op = (string)$input->getArgument('op');
		if (!$this->users->userExists($uid) || preg_match('/^\d+$/', $op) !== 1) {
			$output->writeln('<error>unknown account or invalid operation id</error>');
			return 1;
		}
		try {
			$r = $this->rewind->undo($uid, (int)$op, time(), 'occ');
		} catch (\InvalidArgumentException) {
			$output->writeln('<error>operation ' . $op . ' of ' . $uid . ' not found</error>');
			return 1;
		}
		$output->writeln('Rewind ' . $op . ' undone.');
		return Restore::result($output, $uid, $r);
	}
}
