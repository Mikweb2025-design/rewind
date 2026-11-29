<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Command;

use OCA\Rewind\Domain\Canary;
use OCA\Rewind\Service\CanaryService;
use OCA\Rewind\Service\Config;
use OCA\Rewind\Service\CoverageService;
use OCA\Rewind\Service\FreezeService;
use OCA\Rewind\Service\IncidentService;
use OCA\Rewind\Service\RewindService;
use OCP\App\IAppManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Status extends Command {
	public function __construct(private Config $config, private FreezeService $freeze, private IncidentService $incidents, private RewindService $rewind,
		private CanaryService $canary, private CoverageService $coverage, private IAppManager $apps) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rewind:status')->setDescription('Shield, decoy files, coverage, frozen accounts, incidents and recent rewinds')
			->addOption('json', null, InputOption::VALUE_NONE, 'machine readable output');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$now = time();
		$c = $this->config->all();
		$cov = $this->coverage->report($now, 20);
		$data = [
			'version' => $this->apps->getAppVersion('rewind'), 'shield' => (bool)$c['enabled'], 'mode' => $c['mode'],
			'canary' => ['enabled' => $this->canary->enabled(), 'names' => Canary::NAMES, 'folders' => array_merge(['/'], $c['canary_folders']), 'lastRun' => $this->canary->stats()],
			'coverage' => ['status' => $cov['status'], 'reachDays' => $cov['reachDays'], 'items' => $cov['items']],
			'frozen' => $this->freeze->all(),
			'openIncidents' => array_values(array_filter($this->incidents->list(null, 100), fn ($i) => in_array($i['status'], ['open', 'frozen'], true))),
			'rewinds' => $this->rewind->operations(null, 5),
		];
		if ($input->getOption('json')) {
			$output->writeln((string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
			return 0;
		}
		$modes = ['observe' => 'warn only', 'client' => 'freeze the attacking device', 'user' => 'freeze the whole account'];
		$output->writeln('<info>Rewind ' . $data['version'] . '</info>');
		$output->writeln('Shield:       ' . ($data['shield'] ? '<info>on</info>' : '<error>off</error>') . ', mode ' . $c['mode'] . ' (' . ($modes[$c['mode']] ?? '?') . ')');
		$last = $data['canary']['lastRun'];
		$output->writeln('Decoy files:  ' . ($data['canary']['enabled'] ? 'on' : 'off') . ' in ' . implode(', ', $data['canary']['folders'])
			. ($last ? sprintf(' (last check %s: %d accounts, %d placed)', date('Y-m-d H:i', (int)$last['ts']), $last['users'], $last['created']) : ''));
		$tag = ['ok' => 'info', 'warn' => 'comment', 'bad' => 'error'][$cov['status']];
		$output->writeln("Coverage:     <$tag>" . $cov['status'] . "</$tag>, a rewind reaches back " . ($cov['reachDays'] === null ? 'as far as versions and trash keep files' : $cov['reachDays'] . ' days'));
		foreach ($cov['items'] as $i) {
			if (in_array($i['level'], ['bad', 'warn'], true)) {
				$output->writeln('  [' . $i['level'] . '] ' . $i['id'] . ($i['params'] ? ' ' . json_encode($i['params']) : '') . ($i['fix'] ? '  fix: ' . $i['fix'] : ''));
			}
		}
		$output->writeln('');
		$output->writeln('<comment>Frozen now</comment>' . ($data['frozen'] === [] ? ': none' : ''));
		if ($data['frozen'] !== []) {
			(new Table($output))->setHeaders(['account', 'device', 'since', 'reason', 'score'])->setRows(array_map(fn ($f) => [$f['uid'], $f['client'] ?: 'whole account', date('Y-m-d H:i', (int)$f['started']), $f['reason'], $f['score']], $data['frozen']))->render();
		}
		$output->writeln('<comment>Open incidents</comment>' . ($data['openIncidents'] === [] ? ': none' : ''));
		if ($data['openIncidents'] !== []) {
			Incidents::table($output, $data['openIncidents']);
		}
		$output->writeln('<comment>Recent rewinds</comment>' . ($data['rewinds'] === [] ? ': none' : ''));
		if ($data['rewinds'] !== []) {
			(new Table($output))->setHeaders(['op', 'account', 'folder', 'back to', 'run at', 'steps', 'status'])->setRows(array_map(fn ($o) => [$o['id'], $o['uid'], $o['folder'], date('Y-m-d H:i', $o['target']), date('Y-m-d H:i', $o['created']), array_sum($o['counts']), $o['status']], $data['rewinds']))->render();
		}
		return 0;
	}
}
