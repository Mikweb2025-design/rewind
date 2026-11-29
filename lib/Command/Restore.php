<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Command;

use OCA\Rewind\Domain\TimeSpec;
use OCA\Rewind\Service\RewindService;
use OCP\IConfig;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Restore extends Command {
	public function __construct(private RewindService $rewind, private IUserManager $users, private IConfig $config) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rewind:restore')->setDescription('Bring a folder or file of an account back to a moment in the past (every rewind can be undone)')
			->addArgument('user', InputArgument::REQUIRED, 'account')
			->addArgument('path', InputArgument::REQUIRED, 'folder or file inside the account, "/" = all files')
			->addArgument('moment', InputArgument::REQUIRED, 'e.g. "2026-11-29 10:00", "2h", "3 days ago", "@1764400000"')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'only show the plan')
			->addOption('timezone', null, InputOption::VALUE_REQUIRED, 'time zone of the moment (default: the account\'s time zone, else UTC)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		if (!$this->users->userExists($uid)) {
			$output->writeln('<error>unknown account: ' . $uid . '</error>');
			return 1;
		}
		$now = time();
		try {
			$tz = new \DateTimeZone((string)($input->getOption('timezone') ?: $this->config->getUserValue($uid, 'core', 'timezone', 'UTC') ?: 'UTC'));
			$ts = TimeSpec::parse((string)$input->getArgument('moment'), $now, $tz);
			$path = TimeSpec::path((string)$input->getArgument('path'));
		} catch (\Exception $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
		$when = (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d H:i:s T');
		$p = $this->rewind->preview($uid, $path, $ts, $now);
		$output->writeln("Rewind <info>$path</info> of <info>$uid</info> to <info>$when</info>");
		self::plan($output, $p);
		if ($p['total'] === 0) {
			$output->writeln('Nothing to change: it already looks like it did then.');
			return 0;
		}
		if ($input->getOption('dry-run')) {
			$output->writeln('<comment>Dry run: nothing changed.</comment>');
			return 0;
		}
		$r = $this->rewind->run($uid, $path, $ts, time(), 'occ');
		return self::result($output, $uid, $r);
	}

	public static function plan(OutputInterface $output, array $p): void {
		$names = ['rollback' => 'files go back to an older version', 'restore' => 'deleted files come back', 'trash' => 'newer files go to the trash', 'rename' => 'renames are undone'];
		foreach ($names as $k => $label) {
			if (($p['counts'][$k] ?? 0) > 0) {
				$output->writeln(sprintf('  %5d %s', $p['counts'][$k], $label));
			}
		}
		if ($p['problems'] > 0) {
			$output->writeln('<comment>  ' . $p['problems'] . ' items cannot be restored (no older version or not in the trash any more)</comment>');
		}
		$rows = [];
		$verbose = $output->isVerbose();
		foreach ($p['steps'] as $i => $s) {
			if (!$verbose && $i >= 25) {
				$rows[] = ['…', ($p['total'] - 25) . ' more (-v shows all)', '', ''];
				break;
			}
			$rows[] = [$s['type'], $s['type'] === 'rename' ? $s['from'] . ' -> ' . $s['to'] : $s['path'], date('Y-m-d H:i:s', (int)$s['ts']), $s['status'] ?? ''];
		}
		if ($rows !== []) {
			(new Table($output))->setHeaders(['step', 'path', 'changed at', 'check'])->setRows($rows)->render();
		}
	}

	public static function result(OutputInterface $output, string $uid, array $r): int {
		$output->writeln(sprintf('<info>%s</info>: %d steps done, %d failed', $r['status'], $r['done'], count($r['failed'])));
		foreach (array_slice($r['failed'], 0, 20) as $f) {
			$output->writeln('  failed: ' . $f['type'] . ' ' . $f['path'] . ' (' . $f['why'] . ')');
		}
		$output->writeln('Operation id: ' . $r['op']);
		$output->writeln('Undo with:    occ rewind:undo ' . escapeshellarg($uid) . ' ' . $r['op']);
		return $r['status'] === 'done' ? 0 : 1;
	}
}
