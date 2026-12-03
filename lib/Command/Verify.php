<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Command;

use OCA\Rewind\Service\ChainService;
use OCA\Rewind\Service\Config;
use OCP\IAppConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Verify extends Command {
	public function __construct(private ChainService $chain, private IAppConfig $app) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rewind:verify')->setDescription('Check the tamper evident journal: hash chain, stored anchors and journal seals; names the first broken link')
			->addOption('json', null, InputOption::VALUE_NONE, 'machine readable output')
			->addOption('anchor', null, InputOption::VALUE_NONE, 'only print the newest anchor (keep it somewhere safe)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$now = time();
		$this->chain->start($now);
		if ($input->getOption('anchor')) {
			$this->chain->seal($now, true);
			$output->writeln((string)$this->chain->lastAnchor());
			return 0;
		}
		$this->chain->seal($now, true);
		$r = $this->chain->verify($now);
		$this->app->setValueString(Config::APP, 'chain_state', $r['ok'] ? 'ok' : 'broken', true);
		$this->app->setValueInt(Config::APP, 'chain_checked', $now, true);
		if ($input->getOption('json')) {
			$output->writeln((string)json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
			return $r['ok'] ? 0 : 2;
		}
		$output->writeln(sprintf('Chain: %d links checked, started %s, %d older journal rows are legacy (not covered).', $r['checked'], $r['started'] ? date('Y-m-d H:i', $r['started']) : '-', $r['legacyRows']));
		$output->writeln(sprintf('Anchors: %d stored. Journal seals: %d checked, %d intact, %d expired by the retention, %d broken.', $r['anchors'], $r['seals']['checked'], $r['seals']['ok'], $r['seals']['expired'], count($r['seals']['broken'])));
		if ($r['ok']) {
			$output->writeln('<info>OK: nothing was changed, removed or inserted since the chain started.</info>');
			$output->writeln('Newest anchor: ' . ($r['anchor'] ?? '-'));
			return 0;
		}
		$b = $r['firstBroken'];
		$output->writeln('<error>BROKEN at link ' . ($b['seq'] ?? '?') . ': ' . ($b['reason'] ?? '?') . '</error>');
		foreach ($r['seals']['broken'] as $s) {
			$output->writeln(sprintf('  journal rows %d..%d: expected %d rows, found %d (or content changed)', $s['from'], $s['to'], $s['expected'], $s['found']));
		}
		return 2;
	}
}
