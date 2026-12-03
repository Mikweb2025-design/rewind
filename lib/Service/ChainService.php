<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Rewind\Domain\HashChain;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Tamper evident record of what the shield did (0.4.0): every incident, freeze, lockdown, rewind and drill is a link of an
 * HMAC hash chain (table rw_chain). The journal itself is sealed in blocks: a "seal" link stores the digest of a range of
 * journal rows, so changing or deleting a journaled row later breaks the seal. Anchors (head of the chain) are kept in the
 * app config and written to the Nextcloud log, a second place an attacker has to rewrite as well.
 */
class ChainService {
	private const KEEP_ANCHORS = 40;
	/** @var ?array{seq:int,hash:string} head cached per request */
	private ?array $head = null;

	public function __construct(private IDBConnection $db, private IAppConfig $app, private IConfig $sys, private Config $config, private LoggerInterface $logger) {
	}

	/** system value `rewind_chain_secret` in config.php (outside the database) wins, else a random secret in the app config */
	public function secret(): string {
		$s = (string)$this->sys->getSystemValue('rewind_chain_secret', '');
		if ($s !== '') {
			return $s;
		}
		$s = $this->app->getValueString(Config::APP, 'chain_secret', '', true);
		if ($s === '') {
			$s = bin2hex(random_bytes(32));
			$this->app->setValueString(Config::APP, 'chain_secret', $s, true, true);
		}
		return $s;
	}

	public function started(): bool {
		return $this->count() > 0;
	}

	private function count(): int {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->count('*'))->from('rw_chain');
		return (int)$q->executeQuery()->fetchOne();
	}

	/** starts the chain (idempotent): everything journaled before is "legacy" and only covered by a first seal */
	public function start(int $now): void {
		if ($this->started()) {
			return;
		}
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->max('id'))->from('rw_journal');
		$legacy = (int)$q->executeQuery()->fetchOne();
		$this->config->set('chain_started', $now);
		$this->config->set('chain_legacy_id', $legacy);
		$this->append('genesis', null, null, ['legacyJournalMaxId' => $legacy, 'note' => 'rows up to this id were journaled before the chain existed'], $now);
	}

	/** appends a link; never throws (the shield must not break because of the chain). Returns the sequence number. */
	public function record(string $kind, ?string $uid, ?string $ref, array $data = [], ?int $now = null): ?int {
		try {
			$now ??= time();
			$this->start($now);
			return $this->append($kind, $uid, $ref, $data, $now);
		} catch (\Throwable $e) {
			$this->logger->warning('Rewind chain: ' . $e->getMessage(), ['app' => 'rewind']);
			return null;
		}
	}

	private function append(string $kind, ?string $uid, ?string $ref, array $data, int $now): int {
		$record = ['ts' => $now, 'kind' => $kind, 'uid' => $uid, 'ref' => $ref, 'data' => $data];
		for ($try = 0; $try < 8; $try++) {
			$head = $this->readHead();
			$seq = ($head['seq'] ?? 0) + 1;
			$l = HashChain::link($head['hash'] ?? null, $record, $this->secret(), $seq);
			try {
				$q = $this->db->getQueryBuilder();
				$q->insert('rw_chain')->values(['ts' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'kind' => $q->createNamedParameter($kind), 'uid' => $q->createNamedParameter($uid),
					'ref' => $q->createNamedParameter($ref), 'data' => $q->createNamedParameter(HashChain::canonicalJson($record['data'], false)),
					'prev' => $q->createNamedParameter($head['hash'] ?? ''), 'hash' => $q->createNamedParameter($l['hash'])])->executeStatement();
				$this->head = ['seq' => (int)$q->getLastInsertId(), 'hash' => $l['hash']];
				if ($this->head['seq'] !== $seq) {
					// ids are the sequence: a gap (rolled back insert) is not allowed, renumber on the next row
					$this->head = null;
					throw new \RuntimeException('chain sequence gap at ' . $seq);
				}
				return $seq;
			} catch (\OCP\DB\Exception $e) {
				if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				$this->head = null; // somebody else extended the chain first: retry on the new head
			}
		}
		throw new \RuntimeException('chain busy');
	}

	/** @return ?array{seq:int,hash:string} */
	private function readHead(): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'hash')->from('rw_chain')->orderBy('id', 'DESC')->setMaxResults(1);
		$r = $q->executeQuery()->fetch();
		return $r ? ['seq' => (int)$r['id'], 'hash' => (string)$r['hash']] : null;
	}

	/** rows of the chain shaped for HashChain::verify */
	private function rows(int $from = 0): \Generator {
		$last = $from;
		while (true) {
			$q = $this->db->getQueryBuilder();
			$q->select('*')->from('rw_chain')->where($q->expr()->gt('id', $q->createNamedParameter($last, IQueryBuilder::PARAM_INT)))->orderBy('id', 'ASC')->setMaxResults(2000);
			$rows = $q->executeQuery()->fetchAll();
			if ($rows === []) {
				return;
			}
			foreach ($rows as $r) {
				$last = (int)$r['id'];
				yield ['seq' => $last, 'prev' => $r['prev'] === '' ? null : (string)$r['prev'], 'hash' => (string)$r['hash'], 'record' => [
					'ts' => (int)$r['ts'], 'kind' => (string)$r['kind'], 'uid' => $r['uid'] === null ? null : (string)$r['uid'], 'ref' => $r['ref'] === null ? null : (string)$r['ref'],
					'data' => json_decode((string)$r['data'], true) ?? []]];
			}
		}
	}

	/** digest over journal rows id in (from, to]: every field that matters for an investigation */
	private function journalDigest(int $from, int $to): array {
		$ctx = hash_init('sha256');
		$n = 0;
		$tsMin = null;
		$tsMax = null;
		$last = $from;
		while ($last < $to) {
			$q = $this->db->getQueryBuilder();
			$q->select('id', 'uid', 'action', 'path', 'old_path', 'size', 'ts', 'client', 'flags')->from('rw_journal')
				->where($q->expr()->gt('id', $q->createNamedParameter($last, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->lte('id', $q->createNamedParameter($to, IQueryBuilder::PARAM_INT)))->orderBy('id', 'ASC')->setMaxResults(5000);
			$rows = $q->executeQuery()->fetchAll();
			if ($rows === []) {
				break;
			}
			foreach ($rows as $r) {
				$last = (int)$r['id'];
				hash_update($ctx, implode("\x1f", [$r['id'], $r['uid'], $r['action'], $r['path'], $r['old_path'] ?? '', $r['size'] ?? '', $r['ts'], $r['client'], $r['flags']]) . "\n");
				$n++;
				$tsMin = $tsMin === null ? (int)$r['ts'] : min($tsMin, (int)$r['ts']);
				$tsMax = $tsMax === null ? (int)$r['ts'] : max($tsMax, (int)$r['ts']);
			}
		}
		return ['count' => $n, 'digest' => hash_final($ctx), 'tsMin' => $tsMin, 'tsMax' => $tsMax];
	}

	/** seals the journal rows written since the last seal (and records an anchor). Returns the seal link data, null when nothing is new. */
	public function seal(?int $now = null, bool $force = false): ?array {
		$now ??= time();
		$this->start($now);
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->max('id'))->from('rw_journal');
		$max = (int)$q->executeQuery()->fetchOne();
		$from = max($this->lastSealedId(), (int)$this->config->get('chain_legacy_id'));
		if ($max <= $from) {
			if ($force) {
				$this->anchor($now);
			}
			return null;
		}
		$d = $this->journalDigest($from, $max);
		$data = ['from' => $from, 'to' => $max] + $d;
		$this->append('seal', null, null, $data, $now);
		$this->anchor($now);
		return $data;
	}

	private function lastSealedId(): int {
		$q = $this->db->getQueryBuilder();
		$q->select('data')->from('rw_chain')->where($q->expr()->eq('kind', $q->createNamedParameter('seal')))->orderBy('id', 'DESC')->setMaxResults(1);
		$r = $q->executeQuery()->fetchOne();
		return $r === false ? 0 : (int)(json_decode((string)$r, true)['to'] ?? 0);
	}

	/** keeps the head in the app config (second place) and writes it to the Nextcloud log at most once per day */
	public function anchor(int $now): string {
		$h = $this->readHead() ?? throw new \RuntimeException('no chain');
		$a = HashChain::anchor($h['hash'], $h['seq'], $now);
		$list = $this->anchors();
		$list[] = $a;
		$this->app->setValueArray(Config::APP, 'chain_anchors', array_slice($list, -self::KEEP_ANCHORS), true);
		$day = intdiv($now, 86400);
		if ($this->app->getValueInt(Config::APP, 'chain_logged', 0, true) !== $day) {
			$this->app->setValueInt(Config::APP, 'chain_logged', $day, true);
			$this->logger->warning('Rewind integrity anchor (keep a copy, it proves the history was not rewritten): ' . $a, ['app' => 'rewind']);
		}
		return $a;
	}

	/** @return list<string> */
	public function anchors(): array {
		return array_values(array_filter($this->app->getValueArray(Config::APP, 'chain_anchors', [], true), 'is_string'));
	}

	public function lastAnchor(): ?string {
		$a = $this->anchors();
		return $a === [] ? null : end($a);
	}

	/**
	 * Full check: the chain, every stored anchor and every journal seal.
	 * @return array{ok:bool,started:?int,checked:int,legacy:int,legacyRows:int,firstBroken:?array,anchors:int,seals:array{checked:int,ok:int,expired:int,broken:list<array>},head:?array,anchor:?string}
	 */
	public function verify(int $now): array {
		$secret = $this->secret();
		$res = ['ok' => true, 'started' => (int)$this->config->get('chain_started') ?: null, 'checked' => 0, 'legacy' => 0, 'legacyRows' => (int)$this->config->get('chain_legacy_id'), 'firstBroken' => null,
			'anchors' => 0, 'seals' => ['checked' => 0, 'ok' => 0, 'expired' => 0, 'broken' => []], 'head' => null, 'anchor' => $this->lastAnchor()];
		if (!$this->started()) {
			return $res;
		}
		$anchors = $this->anchors();
		// the newest anchor must be part of the chain (tail cut off otherwise); older ones are compared by seq
		$r = HashChain::verify($this->rows(), $secret, $anchors === [] ? null : end($anchors));
		$res['checked'] = $r['checked'];
		$res['legacy'] = $r['legacy'];
		if (!$r['ok']) {
			$res['ok'] = false;
			$res['firstBroken'] = $r['firstBroken'];
		}
		$byseq = [];
		foreach ($anchors as $a) {
			$p = HashChain::parseAnchor($a);
			if ($p !== null) {
				$byseq[$p['seq']] = $p['hash'];
			}
		}
		if ($byseq !== []) {
			$q = $this->db->getQueryBuilder();
			$q->select('id', 'hash')->from('rw_chain')->where($q->expr()->in('id', $q->createNamedParameter(array_keys($byseq), IQueryBuilder::PARAM_INT_ARRAY)));
			$have = [];
			foreach ($q->executeQuery()->fetchAll() as $row) {
				$have[(int)$row['id']] = (string)$row['hash'];
			}
			foreach ($byseq as $seq => $hash) {
				$res['anchors']++;
				if (($have[$seq] ?? null) !== $hash && $res['ok']) {
					$res['ok'] = false;
					$res['firstBroken'] = ['seq' => $seq, 'reason' => 'missing_anchor'];
				}
			}
		}
		// seals: recompute the digest of the journal rows they cover
		$cut = $now - (int)$this->config->get('retention_days') * 86400;
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'data')->from('rw_chain')->where($q->expr()->eq('kind', $q->createNamedParameter('seal')))->orderBy('id', 'ASC');
		foreach ($q->executeQuery()->fetchAll() as $row) {
			$d = json_decode((string)$row['data'], true) ?: [];
			$res['seals']['checked']++;
			if (($d['tsMax'] ?? $now) < $cut) {
				$res['seals']['expired']++; // the journal rows were purged by the retention: nothing left to compare
				continue;
			}
			$c = $this->journalDigest((int)$d['from'], (int)$d['to']);
			if ($c['count'] === (int)$d['count'] && hash_equals((string)$d['digest'], $c['digest'])) {
				$res['seals']['ok']++;
			} elseif (($d['tsMin'] ?? $now) < $cut) {
				$res['seals']['expired']++; // block partly purged by the retention
			} else {
				$res['seals']['broken'][] = ['seq' => (int)$row['id'], 'from' => (int)$d['from'], 'to' => (int)$d['to'], 'expected' => (int)$d['count'], 'found' => $c['count']];
				if ($res['ok']) {
					$res['ok'] = false;
					$res['firstBroken'] = ['seq' => (int)$row['id'], 'reason' => 'journal_changed'];
				}
			}
		}
		$h = $this->readHead();
		$res['head'] = $h;
		return $res;
	}

	/** the links around an account's records in a period (one unbroken stretch of the chain, at most 400) + the proof verdict, for the forensic bundle */
	public function proof(string $uid, int $from, int $to, int $now): array {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->min('id'), $q->func()->max('id'))->from('rw_chain')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gte('ts', $q->createNamedParameter($from - 60, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->lte('ts', $q->createNamedParameter($to + 60, IQueryBuilder::PARAM_INT)));
		$mm = $q->executeQuery()->fetch(\PDO::FETCH_NUM);
		$links = [];
		if ($mm && $mm[0] !== null) {
			$q = $this->db->getQueryBuilder();
			$q->select('id', 'prev', 'hash')->from('rw_chain')->where($q->expr()->gte('id', $q->createNamedParameter((int)$mm[0], IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->lte('id', $q->createNamedParameter((int)$mm[1], IQueryBuilder::PARAM_INT)))->orderBy('id', 'ASC')->setMaxResults(400);
			foreach ($q->executeQuery()->fetchAll() as $r) {
				$links[] = ['seq' => (int)$r['id'], 'hash' => (string)$r['hash'], 'prev' => $r['prev'] === '' ? null : (string)$r['prev']];
			}
		}
		$v = $this->verify($now);
		return ['links' => $links, 'anchor' => $this->lastAnchor(), 'verdict' => ['ok' => $v['ok'], 'checked' => $v['checked'], 'legacy' => $v['legacyRows'], 'firstBroken' => $v['firstBroken']]];
	}

	/** records of the chain concerning a period (admin list) */
	public function recent(int $limit = 30): array {
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'ts', 'kind', 'uid', 'ref', 'hash')->from('rw_chain')->orderBy('id', 'DESC')->setMaxResults($limit);
		return array_map(fn ($r) => ['seq' => (int)$r['id'], 'ts' => (int)$r['ts'], 'kind' => (string)$r['kind'], 'uid' => $r['uid'], 'ref' => $r['ref'], 'hash' => substr((string)$r['hash'], 0, 16)], $q->executeQuery()->fetchAll());
	}
}
