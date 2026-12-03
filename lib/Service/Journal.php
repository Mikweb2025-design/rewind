<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Persistence of the file journal. */
class Journal {
	public const F_ENCRYPTED = 1;
	public const F_RANSOM_NAME = 2;
	public const F_NOTE = 4;
	/** a decoy file was touched by a device (attack) */
	public const F_CANARY = 8;
	/** a decoy file was touched by its owner in the web interface (warning only) */
	public const F_CANARY_SOFT = 16;
	/** actions that change files (everything the rewind planner and the ransomware detector look at) */
	public const CHANGES = ['create', 'write', 'rename', 'delete', 'copy'];
	/** 0.4.0 events of the data theft guard */
	public const A_DOWNLOAD = 'download';
	public const A_SHARE_LINK = 'share_link';
	public const A_SHARE = 'share';
	public const A_TRASH_PURGE = 'trash_purge';
	public const A_VER_DELETE = 'ver_delete';
	public const EVENTS = ['download', 'share_link', 'share', 'trash_purge', 'ver_delete'];
	/** descriptive bits (column meta) */
	public const M_SYNC = 1;
	public const M_RANGED = 2;
	public const M_ARCHIVE = 4;
	public const M_EXTERNAL = 8;
	public const M_NOPASS = 16;
	public const M_NOEXP = 32;
	/** bits of flags that mean "suspicious" */
	public const SUSPICIOUS = 31;
	/** when true nothing is journalled (Rewind itself reading or cleaning up) */
	public static bool $mute = false;
	/** operation id stamped on events caused by a rewind (set by RewindService while it runs) */
	public static ?int $op = null;

	public function __construct(private IDBConnection $db) {
	}

	public function add(string $uid, string $action, string $path, ?string $old, ?int $fileId, ?int $size, int $ts, string $client, string $ua, string $ip, int $flags = 0, int $meta = 0): int {
		if (self::$mute) {
			return 0;
		}
		$q = $this->db->getQueryBuilder();
		$q->insert('rw_journal')->values([
			'uid' => $q->createNamedParameter($uid), 'file_id' => $q->createNamedParameter($fileId, $fileId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'path' => $q->createNamedParameter(mb_substr($path, 0, 1000)), 'old_path' => $q->createNamedParameter($old === null ? null : mb_substr($old, 0, 1000)),
			'action' => $q->createNamedParameter($action), 'size' => $q->createNamedParameter($size), 'ts' => $q->createNamedParameter($ts, IQueryBuilder::PARAM_INT),
			'client' => $q->createNamedParameter($client), 'ua' => $q->createNamedParameter(mb_substr($ua, 0, 190)), 'ip' => $q->createNamedParameter(mb_substr($ip, 0, 45)),
			'op_id' => $q->createNamedParameter(self::$op), 'flags' => $q->createNamedParameter($flags, IQueryBuilder::PARAM_INT), 'meta' => $q->createNamedParameter($meta, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return $q->getLastInsertId();
	}

	/** rows after $ts inside a folder, oldest first */
	public function after(string $uid, int $ts, string $folder = '/', int $limit = 100000): array {
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'action', 'path', 'old_path', 'ts', 'file_id')->from('rw_journal')
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->gt('ts', $q->createNamedParameter($ts, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->in('action', $q->createNamedParameter(self::CHANGES, IQueryBuilder::PARAM_STR_ARRAY)))->orderBy('id', 'ASC')->setMaxResults($limit);
		$f = '/' . trim($folder, '/');
		if ($f !== '/') {
			$q->andWhere($q->expr()->orX($q->expr()->eq('path', $q->createNamedParameter($f)), $q->expr()->like('path', $q->createNamedParameter($this->db->escapeLikeParameter($f) . '/%'))));
		}
		$rows = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$rows[] = ['id' => (int)$r['id'], 'action' => (string)$r['action'], 'path' => (string)$r['path'], 'old_path' => $r['old_path'] === null ? null : (string)$r['old_path'],
				'ts' => (int)$r['ts'], 'file_id' => $r['file_id'] === null ? null : (int)$r['file_id']];
		}
		return $rows;
	}

	/** counts of the window for one account (and device) used by the detector */
	public function window(string $uid, ?string $client, int $since): array {
		$q = $this->db->getQueryBuilder();
		$q->select('action')->selectAlias($q->func()->count('*'), 'c')->from('rw_journal')
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->gte('ts', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->isNull('op_id'))->groupBy('action');
		if ($client !== null) {
			$q->andWhere($q->expr()->eq('client', $q->createNamedParameter($client)));
		}
		$by = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$by[(string)$r['action']] = (int)$r['c'];
		}
		$flag = function (int $bit) use ($uid, $client, $since): int {
			$q = $this->db->getQueryBuilder();
			$q->select($q->func()->count('*'))->from('rw_journal')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
				->andWhere($q->expr()->gte('ts', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->isNull('op_id'))
				->andWhere($q->expr()->gt($q->createFunction('(flags & ' . $bit . ')'), $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
			if ($client !== null) {
				$q->andWhere($q->expr()->eq('client', $q->createNamedParameter($client)));
			}
			return (int)$q->executeQuery()->fetchOne();
		};
		return ['writes' => $by['write'] ?? 0, 'renames' => $by['rename'] ?? 0, 'deletes' => $by['delete'] ?? 0, 'creates' => ($by['create'] ?? 0) + ($by['copy'] ?? 0),
			'encrypted' => $flag(self::F_ENCRYPTED), 'ransomNames' => $flag(self::F_RANSOM_NAME), 'notes' => $flag(self::F_NOTE), 'canary' => $flag(self::F_CANARY)];
	}

	/** (uid, client) pairs with recent suspicious flags or high volume, for the safety net job */
	public function activeClients(int $since, int $minEvents): array {
		$q = $this->db->getQueryBuilder();
		$q->select('uid', 'client')->selectAlias($q->func()->count('*'), 'c')->from('rw_journal')
			->where($q->expr()->gte('ts', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->isNull('op_id'))
			->groupBy('uid', 'client');
		$out = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			if ((int)$r['c'] >= max(5, intdiv($minEvents, 4))) {
				$out[] = [(string)$r['uid'], (string)$r['client']];
			}
		}
		return $out;
	}

	/** events per window (for the baseline) of the last days */
	public function perWindow(string $uid, int $from, int $to, int $windowSec): array {
		$q = $this->db->getQueryBuilder();
		$q->select('ts')->from('rw_journal')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gte('ts', $q->createNamedParameter($from, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->lt('ts', $q->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->isNull('op_id'))->andWhere($q->expr()->in('action', $q->createNamedParameter(self::CHANGES, IQueryBuilder::PARAM_STR_ARRAY)))->setMaxResults(20000);
		$b = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$k = intdiv((int)$r['ts'], $windowSec);
			$b[$k] = ($b[$k] ?? 0) + 1;
		}
		return array_values($b);
	}

	/** activity buckets for the timeline chart: [ts, total, flagged] */
	public function histogram(string $uid, int $from, int $to, int $bucket, string $folder = '/'): array {
		$q = $this->db->getQueryBuilder();
		$q->select('ts', 'flags', 'path')->from('rw_journal')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gte('ts', $q->createNamedParameter($from, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->lte('ts', $q->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->in('action', $q->createNamedParameter(self::CHANGES, IQueryBuilder::PARAM_STR_ARRAY)))->setMaxResults(200000);
		$f = '/' . trim($folder, '/');
		if ($f !== '/') {
			$q->andWhere($q->expr()->like('path', $q->createNamedParameter($this->db->escapeLikeParameter($f) . '/%')));
		}
		$b = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$k = intdiv((int)$r['ts'] - $from, $bucket);
			$b[$k] ??= [0, 0];
			$b[$k][0]++;
			if (((int)$r['flags']) > 0) {
				$b[$k][1]++;
			}
		}
		$out = [];
		for ($k = 0, $n = intdiv($to - $from, $bucket); $k <= $n; $k++) {
			$out[] = [$from + $k * $bucket, $b[$k][0] ?? 0, $b[$k][1] ?? 0];
		}
		return $out;
	}

	/** grouped activity for the list: one row per (day-part, device, action) */
	public function recent(string $uid, int $from, int $to, string $folder = '/', int $limit = 300): array {
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'action', 'path', 'old_path', 'ts', 'client', 'ua', 'ip', 'flags', 'op_id')->from('rw_journal')
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->gte('ts', $q->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->lte('ts', $q->createNamedParameter($to, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->neq('action', $q->createNamedParameter(self::A_DOWNLOAD)))->orderBy('id', 'DESC')->setMaxResults($limit);
		$f = '/' . trim($folder, '/');
		if ($f !== '/') {
			$q->andWhere($q->expr()->like('path', $q->createNamedParameter($this->db->escapeLikeParameter($f) . '/%')));
		}
		return $q->executeQuery()->fetchAll();
	}

	/** every row of an account in a period (incident report), oldest first */
	public function between(string $uid, int $from, int $to, int $limit = 20000): array {
		$q = $this->db->getQueryBuilder();
		$q->select('action', 'path', 'old_path', 'ts', 'client', 'flags', 'op_id', 'size', 'meta')->from('rw_journal')
			->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->gte('ts', $q->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->lte('ts', $q->createNamedParameter($to, IQueryBuilder::PARAM_INT)))->orderBy('id', 'ASC')->setMaxResults($limit);
		return array_map(fn ($r) => ['action' => (string)$r['action'], 'path' => (string)$r['path'], 'old_path' => $r['old_path'] === null ? null : (string)$r['old_path'], 'ts' => (int)$r['ts'],
			'client' => (string)$r['client'], 'flags' => (int)$r['flags'], 'op_id' => $r['op_id'] === null ? null : (int)$r['op_id'], 'size' => $r['size'] === null ? null : (int)$r['size'], 'meta' => (int)$r['meta']], $q->executeQuery()->fetchAll());
	}

	/** file ids written in a period (restore drill candidates: they have versions) */
	public function writtenFiles(string $uid, int $since, int $limit = 400): array {
		$q = $this->db->getQueryBuilder();
		$q->selectDistinct(['file_id', 'path'])->from('rw_journal')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->eq('action', $q->createNamedParameter('write')))->andWhere($q->expr()->gte('ts', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->isNotNull('file_id'))->andWhere($q->expr()->isNull('op_id'))->setMaxResults($limit);
		return array_map(fn ($r) => ['id' => (int)$r['file_id'], 'path' => (string)$r['path']], $q->executeQuery()->fetchAll());
	}

	/** events of the data theft guard for one account (and device), oldest first; shape of Domain\Exfil */
	public function exfilEvents(string $uid, ?string $client, int $since, int $limit = 20000): array {
		$q = $this->db->getQueryBuilder();
		$q->select('action', 'path', 'ts', 'size', 'meta', 'file_id')->from('rw_journal')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gte('ts', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->isNull('op_id'))
			->andWhere($q->expr()->in('action', $q->createNamedParameter(['download', 'share_link', 'share', 'trash_purge', 'ver_delete', 'delete'], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('id', 'ASC')->setMaxResults($limit);
		if ($client !== null) {
			$q->andWhere($q->expr()->eq('client', $q->createNamedParameter($client)));
		}
		$map = ['download' => 'download', 'share_link' => 'share_public_create', 'share' => 'share_create', 'trash_purge' => 'trash_empty', 'ver_delete' => 'version_delete', 'delete' => 'file_delete'];
		$out = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$m = (int)$r['meta'];
			$e = ['ts' => (int)$r['ts'], 'type' => $map[$r['action']], 'path' => (string)$r['path'], 'bytes' => (int)($r['size'] ?? 0)];
			if (in_array($e['type'], ['trash_empty', 'version_delete'], true)) {
				$e['count'] = max(1, (int)($r['size'] ?? 1)); // items purged by this event
			} elseif ($e['type'] === 'file_delete') {
				$e['count'] = 1;
			}
			if ($e['type'] === 'download') {
				$e['isSync'] = ($m & self::M_SYNC) !== 0;
				$e['ranged'] = ($m & self::M_RANGED) !== 0;
				$e['count'] = ($m & self::M_ARCHIVE) !== 0 ? 2 : 1;
			} elseif ($e['type'] === 'share_public_create') {
				$e['hasPassword'] = ($m & self::M_NOPASS) === 0;
				$e['hasExpiry'] = ($m & self::M_NOEXP) === 0;
			} elseif ($e['type'] === 'share_create') {
				$e['external'] = ($m & self::M_EXTERNAL) !== 0;
			}
			$out[] = $e;
		}
		return $out;
	}

	/** rows for the live radar: newest first, all actions, one account or every account (admin) */
	public function radar(?string $uid, int $since, int $limit = 600): array {
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'uid', 'action', 'path', 'ts', 'client', 'ua', 'flags', 'size', 'op_id')->from('rw_journal')
			->where($q->expr()->gte('ts', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))->orderBy('id', 'DESC')->setMaxResults($limit);
		if ($uid !== null) {
			$q->andWhere($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		}
		return array_map(fn ($r) => ['id' => (int)$r['id'], 'uid' => (string)$r['uid'], 'action' => (string)$r['action'], 'path' => (string)$r['path'], 'ts' => (int)$r['ts'], 'client' => (string)$r['client'],
			'ua' => (string)$r['ua'], 'flags' => (int)$r['flags'], 'size' => $r['size'] === null ? null : (int)$r['size'], 'rewind' => $r['op_id'] !== null], $q->executeQuery()->fetchAll());
	}

	/** first journal entry per account (coverage panel) */
	public function oldestPerUser(): array {
		$q = $this->db->getQueryBuilder();
		$q->select('uid')->selectAlias($q->func()->min('ts'), 'first')->from('rw_journal')->groupBy('uid');
		$out = [];
		foreach ($q->executeQuery()->fetchAll() as $r) {
			$out[(string)$r['uid']] = (int)$r['first'];
		}
		return $out;
	}

	public function oldest(string $uid): ?int {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->min('ts'))->from('rw_journal')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		$v = $q->executeQuery()->fetchOne();
		return $v === false || $v === null ? null : (int)$v;
	}

	public function purge(int $before): int {
		$q = $this->db->getQueryBuilder();
		return $q->delete('rw_journal')->where($q->expr()->lt('ts', $q->createNamedParameter($before, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function deleteUser(string $uid): void {
		foreach (['rw_journal', 'rw_freeze', 'rw_incident', 'rw_operation', 'rw_drill', 'rw_adrill', 'rw_posture'] as $t) {
			$q = $this->db->getQueryBuilder();
			$q->delete($t)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
		}
	}
}
