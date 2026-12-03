<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Command;

use OCA\Rewind\Service\AttackDrillService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class DrillAttack extends Command {
	public function __construct(private AttackDrillService $attack, private IUserManager $users) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rewind:drill-attack')->setDescription('Attack drill: a harmless ransomware simulation inside /Rewind-Drill/ of one account; measures detection, freeze and the rewind')
			->addArgument('user', InputArgument::REQUIRED, 'account (its Rewind-Drill folder is the only thing touched)')
			->addOption('json', null, InputOption::VALUE_NONE, 'machine readable output');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		if (!$this->users->userExists($uid)) {
			$output->writeln('<error>unknown account: ' . $uid . '</error>');
			return 1;
		}
		$json = (bool)$input->getOption('json');
		$r = $this->attack->runAll($uid, time(), $json ? null : fn ($s) => $output->writeln('  ' . ($s['phase'] ?? '?') . ' ' . ($s['encrypted'] ?? 0) . ' files attacked'));
		if (!($r['ok'] ?? false)) {
			$output->writeln('<error>drill not run: ' . ($r['error'] ?? '?') . '</error>');
			return 1;
		}
		$res = $r['result'] ?? [];
		if ($json) {
			$output->writeln((string)json_encode($res, JSON_PRETTY_PRINT));
			return ($res['verdict']['level'] ?? 'bad') === 'bad' ? 2 : 0;
		}
		$s = fn ($ms) => $ms === null ? 'never' : number_format($ms / 1000, 1) . ' s';
		$output->writeln(sprintf('Mode: %s. Detected: %s. Frozen: %s. Writes blocked after the freeze: %s.', $res['mode'], $s($res['detectMs']), $s($res['freezeMs']), $res['blocked'] === null ? 'n/a' : ($res['blocked'] ? 'yes' : 'NO')));
		$output->writeln(sprintf('Restored %d/%d files byte for byte: %s (extra files left: %d). Verdict: %s', $res['restored'], $res['restoreTotal'], $res['exact'] ? 'yes' : 'NO', $res['extra'], strtoupper($res['verdict']['level'])));
		return $res['verdict']['level'] === 'bad' ? 2 : 0;
	}
}
