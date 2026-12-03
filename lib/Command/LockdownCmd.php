<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Command;

use OCA\Rewind\Service\LockdownService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class LockdownCmd extends Command {
	public function __construct(private LockdownService $lockdown, private IUserManager $users) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rewind:lockdown')->setDescription('Panic button for an account: freeze writes, revoke app passwords and sessions, disable public links. --lift ends it')
			->addArgument('user', InputArgument::REQUIRED, 'account')
			->addOption('lift', null, InputOption::VALUE_NONE, 'lift the lockdown (writes are allowed again; revoked passwords and links stay revoked)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		if (!$this->users->userExists($uid)) {
			$output->writeln('<error>unknown account: ' . $uid . '</error>');
			return 1;
		}
		if ($input->getOption('lift')) {
			$output->writeln($this->lockdown->lift($uid, 'occ', time()) ? "<info>Lockdown of $uid lifted.</info>" : "$uid is not in lockdown.");
			return 0;
		}
		$r = $this->lockdown->lock($uid, 'occ', null, time());
		if (!$r['ok']) {
			$output->writeln('<comment>' . $uid . ' is already in lockdown.</comment>');
			return 1;
		}
		$output->writeln("<info>Lockdown of $uid:</info> writes frozen, {$r['tokens']} app passwords/sessions revoked, {$r['links']} public links disabled, incident #{$r['incident']} opened.");
		return 0;
	}
}
