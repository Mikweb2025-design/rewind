<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Command;

use OCA\Rewind\Service\FreezeService;
use OCA\Rewind\Service\IncidentService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Incidents extends Command {
	public function __construct(private IncidentService $incidents, private FreezeService $freeze, private IUserManager $users) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rewind:incidents')->setDescription('List incidents of the ransomware shield, or unfreeze an account')
			->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'only this account')
			->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'how many', '20')
			->addOption('unfreeze', null, InputOption::VALUE_REQUIRED, 'release every freeze of this account (only when its devices are clean)')
			->addOption('json', null, InputOption::VALUE_NONE, 'machine readable output');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$un = $input->getOption('unfreeze');
		if (is_string($un) && $un !== '') {
			if (!$this->users->userExists($un)) {
				$output->writeln('<error>unknown account: ' . $un . '</error>');
				return 1;
			}
			$n = $this->freeze->release($un, time());
			$output->writeln($n > 0 ? "<info>$un unfrozen</info> ($n freeze" . ($n > 1 ? 's' : '') . ' released)' : "$un was not frozen");
			return 0;
		}
		$user = $input->getOption('user');
		$limit = max(1, min(1000, (int)$input->getOption('limit')));
		$list = $this->incidents->list(is_string($user) && $user !== '' ? $user : null, $limit);
		if ($input->getOption('json')) {
			$output->writeln((string)json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
			return 0;
		}
		if ($list === []) {
			$output->writeln('No incidents.');
			return 0;
		}
		self::table($output, $list);
		return 0;
	}

	public static function table(OutputInterface $output, array $list): void {
		(new Table($output))->setHeaders(['id', 'account', 'started', 'score', 'files', 'status', 'reasons', 'device'])
			->setRows(array_map(fn ($i) => [$i['id'], $i['uid'], date('Y-m-d H:i:s', $i['started']), $i['score'], $i['files'], $i['status'], implode(', ', $i['reasons']), mb_substr($i['ua'] !== '' ? $i['ua'] : $i['client'], 0, 40)], $list))->render();
	}
}
