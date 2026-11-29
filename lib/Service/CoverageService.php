<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Rewind\Domain\Coverage;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/** Collects the facts for the coverage panel (versions, trash bin, background jobs, per account history) and lets Domain\Coverage judge them. */
class CoverageService {
	public function __construct(
		private IConfig $system,
		private IAppConfig $appConfig,
		private IAppManager $apps,
		private IDBConnection $db,
		private IMimeTypeLoader $mimes,
		private Journal $journal,
		private LoggerInterface $logger,
	) {
	}

	public function facts(int $now): array {
		return [
			'versions_app' => self::appEnabled($this->apps, 'files_versions'),
			'trash_app' => self::appEnabled($this->apps, 'files_trashbin'),
			'versions' => (string)$this->system->getSystemValue('versions_retention_obligation', 'auto'),
			'trash' => (string)$this->system->getSystemValue('trashbin_retention_obligation', 'auto'),
			'cron_mode' => $this->core('backgroundjobs_mode', 'ajax'),
			'last_cron' => (int)$this->core('lastcron', '0'),
			'now' => $now,
		];
	}

	/** enabled for at least one account: isEnabledForAnyone() exists since Nextcloud 32, isInstalled() means the same before */
	public static function appEnabled(IAppManager $apps, string $id): bool {
		return method_exists($apps, 'isEnabledForAnyone') ? $apps->isEnabledForAnyone($id) : $apps->isInstalled($id);
	}

	/** @return array evaluation of Domain\Coverage plus per account rows (largest accounts first, at most $limit) */
	public function report(int $now, int $limit = 50): array {
		$r = Coverage::evaluate($this->facts($now));
		$users = [];
		try {
			$users = $this->users($now, $r['reachDays'], $limit);
		} catch (\Throwable $e) {
			$this->logger->warning('Rewind coverage: ' . $e->getMessage(), ['app' => 'rewind']);
		}
		return $r + ['users' => $users, 'generated' => $now];
	}

	private function core(string $key, string $default): string {
		try {
			return (string)$this->appConfig->getValueString('core', $key, $default);
		} catch (\Throwable) {
			// stored with another type by older versions
			try {
				return (string)$this->appConfig->getValueInt('core', $key, (int)$default);
			} catch (\Throwable) {
				return $default;
			}
		}
	}

	private function users(int $now, ?int $policyDays, int $limit): array {
		$folder = $this->mimes->getId('httpd/unix-directory');
		$storages = [];
		$q = $this->db->getQueryBuilder();
		$q->select('numeric_id', 'id')->from('storages');
		foreach ($q->executeQuery()->fetchAll() as $s) {
			$uid = Coverage::storageUser((string)$s['id']);
			if ($uid !== null) {
				$storages[(int)$s['numeric_id']] = $uid;
			}
		}
		if ($storages === []) {
			return [];
		}
		// files per account (home storage, files/ tree)
		$files = [];
		$q = $this->db->getQueryBuilder();
		$q->select('storage')->selectAlias($q->func()->count('fileid'), 'n')->from('filecache')
			->where($q->expr()->like('path', $q->createNamedParameter('files/%')))->andWhere($q->expr()->neq('mimetype', $q->createNamedParameter($folder, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->in('storage', $q->createNamedParameter(array_keys($storages), IQueryBuilder::PARAM_INT_ARRAY)))->groupBy('storage');
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$files[(int)$r['storage']] = (int)$r['n'];
		}
		// files with at least one older version (files_versions keeps a row for the current version too: timestamp = mtime)
		$hist = [];
		$oldestVersion = [];
		if ($this->db->tableExists('files_versions')) {
			$q = $this->db->getQueryBuilder();
			$q->select('f.storage')->selectAlias($q->createFunction('COUNT(DISTINCT ' . $q->getColumnName('f.fileid') . ')'), 'n')->selectAlias($q->func()->min('v.timestamp'), 'oldest')
				->from('files_versions', 'v')->innerJoin('v', 'filecache', 'f', $q->expr()->eq('f.fileid', 'v.file_id'))
				->where($q->expr()->lt('v.timestamp', 'f.mtime'))->andWhere($q->expr()->like('f.path', $q->createNamedParameter('files/%')))
				->andWhere($q->expr()->in('f.storage', $q->createNamedParameter(array_keys($storages), IQueryBuilder::PARAM_INT_ARRAY)))->groupBy('f.storage');
			foreach ($q->executeQuery()->fetchAll() as $r) {
				$hist[(int)$r['storage']] = (int)$r['n'];
				$oldestVersion[(int)$r['storage']] = (int)$r['oldest'];
			}
		}
		$trash = [];
		if ($this->db->tableExists('files_trash')) {
			$q = $this->db->getQueryBuilder();
			$q->select('user')->selectAlias($q->func()->min('timestamp'), 'oldest')->selectAlias($q->func()->count('*'), 'n')->from('files_trash')->groupBy('user');
			foreach ($q->executeQuery()->fetchAll() as $r) {
				$trash[(string)$r['user']] = ['oldest' => (int)$r['oldest'], 'n' => (int)$r['n']];
			}
		}
		$journal = $this->journal->oldestPerUser();
		$rows = [];
		foreach ($storages as $sid => $uid) {
			if (!isset($files[$sid]) && !isset($journal[$uid])) {
				continue;
			}
			$u = Coverage::user($files[$sid] ?? 0, $hist[$sid] ?? 0, $journal[$uid] ?? null, $policyDays, $now);
			$rows[] = ['uid' => $uid, 'oldestVersion' => $oldestVersion[$sid] ?? null, 'oldestTrash' => $trash[$uid]['oldest'] ?? null, 'trashItems' => $trash[$uid]['n'] ?? 0, 'journalFrom' => $journal[$uid] ?? null] + $u;
		}
		usort($rows, fn ($a, $b) => $b['files'] <=> $a['files'] ?: strcmp($a['uid'], $b['uid']));
		return array_slice($rows, 0, $limit);
	}
}
