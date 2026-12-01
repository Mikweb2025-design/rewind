<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Files_Versions\Versions\IVersionManager;
use OCA\Rewind\Domain\Drill;
use OCA\Rewind\Domain\Signals;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Restore drill: reads a sample of files back from their oldest kept version and from the trash bin, byte by byte,
 * and records how many came back intact and clean. Never changes a file.
 */
class DrillService {
	/** files bigger than this are checked on their first bytes only (the size is trusted) */
	private const READ_MAX = 33554432;

	public function __construct(
		private IDBConnection $db,
		private IRootFolder $root,
		private Journal $journal,
		private RewindService $rewind,
		private LoggerInterface $logger,
	) {
	}

	/** @return array summary of Domain\Drill plus id, ts, uid and the per file results */
	public function run(string $uid, int $now): array {
		$results = [];
		try {
			$results = $this->probe($uid, $now);
		} catch (\Throwable $e) {
			$this->logger->warning('Rewind restore drill for ' . $uid . ': ' . $e->getMessage(), ['app' => 'rewind']);
		}
		$sum = Drill::summary($results);
		$q = $this->db->getQueryBuilder();
		$q->insert('rw_drill')->values([
			'uid' => $q->createNamedParameter($uid), 'ts' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'sampled' => $q->createNamedParameter($sum['sampled'], IQueryBuilder::PARAM_INT), 'ok' => $q->createNamedParameter($sum['ok'], IQueryBuilder::PARAM_INT),
			'bad' => $q->createNamedParameter($sum['bad'], IQueryBuilder::PARAM_INT),
			'score' => $q->createNamedParameter($sum['score'], $sum['score'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'oldest' => $q->createNamedParameter($sum['oldest'], $sum['oldest'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'result' => $q->createNamedParameter(json_encode(['byOutcome' => $sum['byOutcome'], 'neutral' => $sum['neutral'], 'files' => array_slice($results, 0, 60)], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)),
		])->executeStatement();
		$id = $q->getLastInsertId();
		// keep the last 12 drills of an account
		$old = $this->db->getQueryBuilder();
		$old->select('id')->from('rw_drill')->where($old->expr()->eq('uid', $old->createNamedParameter($uid)))->orderBy('id', 'DESC')->setFirstResult(12)->setMaxResults(100);
		$ids = array_map(fn ($r) => (int)$r['id'], $old->executeQuery()->fetchAll());
		if ($ids !== []) {
			$d = $this->db->getQueryBuilder();
			$d->delete('rw_drill')->where($d->expr()->in('id', $d->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
		}
		return ['id' => $id, 'uid' => $uid, 'ts' => $now, 'files' => array_slice($results, 0, 60)] + $sum;
	}

	/** @return list<array> one result per probed file */
	private function probe(string $uid, int $now): array {
		$user = $this->rewind->user($uid);
		$uf = $this->root->getUserFolder($uid);
		$candidates = [];
		foreach ($this->journal->writtenFiles($uid, $now - 90 * 86400) as $w) {
			$candidates[] = ['id' => $w['id'], 'path' => $w['path'], 'changed' => true];
		}
		try {
			foreach ($uf->getRecent(80) as $n) {
				if ($n instanceof File) {
					$candidates[] = ['id' => $n->getId(), 'path' => '/' . ltrim((string)$uf->getRelativePath($n->getPath()), '/'), 'changed' => false];
				}
			}
		} catch (\Throwable) {
		}
		$out = [];
		$vm = \OC::$server->get(IVersionManager::class);
		foreach (Drill::pick($candidates, Drill::SAMPLE, crc32($uid . date('oW', $now))) as $c) {
			$node = $this->rewind->node($uf, $c['id'], $c['path']);
			if (!$node instanceof File) {
				continue;
			}
			$path = '/' . ltrim((string)$uf->getRelativePath($node->getPath()), '/');
			try {
				$oldest = null;
				$count = 0;
				foreach ($vm->getVersionsForFile($user, $node) as $v) {
					// Nextcloud lists the current content as a version too: only older ones prove anything
					if ($v->getTimestamp() >= $node->getMTime()) {
						continue;
					}
					$count++;
					if ($oldest === null || $v->getTimestamp() < $oldest->getTimestamp()) {
						$oldest = $v;
					}
				}
				if ($oldest === null) {
					$p = ['kind' => 'current', 'path' => $path, 'versions' => 0, 'error' => null];
				} else {
					$p = ['kind' => 'version', 'path' => $path, 'versions' => $count, 'ts' => (int)$oldest->getTimestamp(), 'size' => (int)$oldest->getSize()] + $this->read(fn () => $vm->read($oldest), (int)$oldest->getSize());
				}
			} catch (\Throwable $e) {
				$p = ['kind' => 'version', 'path' => $path, 'error' => 'error'];
			}
			$out[] = $this->result($p);
		}
		// the trash bin: a deleted file must come back too
		$trash = array_values(array_filter($this->rewind->trashItems($user), fn ($t) => $t->getType() === FileInfo::TYPE_FILE && !str_starts_with((string)$t->getName(), '!Rewind-canary')
			// what ransomware left behind is not data anybody wants back
			&& !Signals::ransomName(basename((string)$t->getOriginalLocation())) && !Signals::ransomNote(basename((string)$t->getOriginalLocation()))));
		mt_srand(crc32($uid . 'trash' . date('oW', $now)));
		shuffle($trash);
		mt_srand();
		foreach (array_slice($trash, 0, Drill::TRASH_SAMPLE) as $t) {
			$path = '/' . ltrim((string)$t->getOriginalLocation(), '/');
			try {
				$node = $this->root->get('/' . $uid . '/files_trashbin/files' . $t->getTrashPath());
				$p = $node instanceof File
					? ['kind' => 'trash', 'path' => $path, 'ts' => (int)$t->getDeletedTime(), 'size' => (int)$node->getSize()] + $this->read(fn () => $node->fopen('r'), (int)$node->getSize())
					: ['kind' => 'trash', 'path' => $path, 'error' => 'not_a_file'];
			} catch (\Throwable) {
				$p = ['kind' => 'trash', 'path' => $path, 'error' => 'error'];
			}
			$out[] = $this->result($p);
		}
		return $out;
	}

	private function result(array $p): array {
		return ['path' => $p['path'], 'kind' => $p['kind'], 'outcome' => Drill::judge($p), 'ts' => $p['ts'] ?? null, 'size' => $p['size'] ?? null, 'read' => $p['read'] ?? null, 'versions' => $p['versions'] ?? null];
	}

	/** read a stream to the end (or its first bytes when it is very big); returns read byte count, first bytes and error */
	private function read(callable $open, int $size): array {
		try {
			$h = $open();
			if (!is_resource($h)) {
				return ['error' => 'unreadable'];
			}
			$head = '';
			$n = 0;
			$big = $size > self::READ_MAX;
			while (!feof($h)) {
				$chunk = fread($h, 1048576);
				if ($chunk === false || $chunk === '') {
					break;
				}
				if (strlen($head) < 8192) {
					$head .= substr($chunk, 0, 8192 - strlen($head));
				}
				$n += strlen($chunk);
				if ($big && $n >= 1048576) {
					break;
				}
			}
			fclose($h);
			return ['read' => $big ? $size : $n, 'head' => $head, 'error' => null];
		} catch (\Throwable) {
			return ['error' => 'unreadable'];
		}
	}

	/** latest drills of an account, newest first */
	public function history(string $uid, int $limit = 8): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_drill')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('id', 'DESC')->setMaxResults($limit);
		return array_map(fn ($r) => $this->shape($r, false), $q->executeQuery()->fetchAll());
	}

	public function latest(string $uid): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_drill')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('id', 'DESC')->setMaxResults(1);
		$r = $q->executeQuery()->fetch();
		return $r ? $this->shape($r, true) : null;
	}

	/** latest drill of every account (admin) */
	public function latestAll(int $limit = 200): array {
		$q = $this->db->getQueryBuilder();
		$q->select('uid')->selectAlias($q->func()->max('id'), 'last')->from('rw_drill')->groupBy('uid')->setMaxResults($limit);
		$ids = array_map(fn ($r) => (int)$r['last'], $q->executeQuery()->fetchAll());
		if ($ids === []) {
			return [];
		}
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_drill')->where($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))->orderBy('score', 'ASC');
		return array_map(fn ($r) => $this->shape($r, false), $q->executeQuery()->fetchAll());
	}

	/** accounts that have a journal (the drill only makes sense where Rewind watches) */
	public function accounts(): array {
		return array_keys($this->journal->oldestPerUser());
	}

	private function shape(array $r, bool $files): array {
		$res = json_decode((string)$r['result'], true) ?: [];
		$score = $r['score'] === null ? null : (int)$r['score'];
		$out = ['id' => (int)$r['id'], 'uid' => (string)$r['uid'], 'ts' => (int)$r['ts'], 'sampled' => (int)$r['sampled'], 'ok' => (int)$r['ok'], 'bad' => (int)$r['bad'],
			'neutral' => (int)($res['neutral'] ?? 0), 'score' => $score, 'level' => Drill::level($score), 'oldest' => $r['oldest'] === null ? null : (int)$r['oldest'], 'byOutcome' => $res['byOutcome'] ?? []];
		if ($files) {
			$out['files'] = $res['files'] ?? [];
		}
		return $out;
	}
}
