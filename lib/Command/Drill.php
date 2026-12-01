<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Command;

use OCA\Rewind\Service\DrillService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Drill extends Command {
	public function __construct(private DrillService $drill, private IUserManager $users) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rewind:drill')->setDescription('Restore drill: read a sample of files back from versions and the trash bin to prove a rewind would work (changes nothing)')
			->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'only this account (default: every watched account)')
			->addOption('show', null, InputOption::VALUE_NONE, 'only show the latest results, do not run')
			->addOption('json', null, InputOption::VALUE_NONE, 'machine readable output');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$user = $input->getOption('user');
		if (is_string($user) && $user !== '' && !$this->users->userExists($user)) {
			$output->writeln('<error>unknown account: ' . $user . '</error>');
			return 1;
		}
		$accounts = is_string($user) && $user !== '' ? [$user] : $this->drill->accounts();
		$rows = [];
		foreach ($accounts as $uid) {
			$rows[] = $input->getOption('show') ? $this->drill->latest($uid) : $this->drill->run($uid, time());
		}
		$rows = array_values(array_filter($rows));
		if ($input->getOption('json')) {
			$output->writeln((string)json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
			return 0;
		}
		if ($rows === []) {
			$output->writeln('No drills.');
			return 0;
		}
		(new Table($output))->setHeaders(['account', 'when', 'score', 'files checked', 'intact', 'failed', 'no history', 'provably back to'])
			->setRows(array_map(fn ($d) => [$d['uid'], date('Y-m-d H:i', $d['ts']), $d['score'] === null ? '-' : $d['score'] . ' %', $d['sampled'], $d['ok'], $d['bad'], $d['neutral'],
				$d['oldest'] === null ? '-' : date('Y-m-d H:i', $d['oldest'])], $rows))->render();
		$failed = array_filter($rows, fn ($d) => $d['level'] === 'bad');
		return $failed === [] ? 0 : 2;
	}
}
