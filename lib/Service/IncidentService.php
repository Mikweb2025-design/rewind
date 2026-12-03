<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Rewind\Domain\AttackDrill;
use OCA\Rewind\Domain\Detector;
use OCA\Rewind\Domain\Exfil;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Runs the detector for an account/device, keeps incidents and decides about freezing. */
class IncidentService {
	public function __construct(
		private IDBConnection $db,
		private Journal $journal,
		private Config $config,
		private FreezeService $freeze,
		private AlertService $alerts,
		private ChainService $chain,
		private ExfilService $exfil,
		private ShareGuard $links,
	) {
	}

	/** evaluate one account/device now; returns the score */
	public function evaluate(string $uid, string $client, int $now): int {
		$c = $this->config->all();
		if (!$c['enabled'] || in_array($uid, $c['excluded_users'], true)) {
			return 0;
		}
		$win = (int)$c['window'];
		$since = max($now - $win, $this->freeze->lastEnded($uid) + 1);
		$w = $this->journal->window($uid, $client, $since);
		$base = Detector::baseline($this->journal->perWindow($uid, $now - 7 * 86400, $now - $win, $win));
		$r = Detector::score($w, $base, (int)$c['min_events']);
		// attackers also wipe versions and the trash bin: that raises the score of a ransomware like burst
		$sig = $this->exfil->signals($uid, $client, $now);
		if ($sig !== [] && $r['score'] >= 20) {
			$e = Exfil::escalate($r['score'], $sig, $this->exfil->options());
			if ($e['escalated']) {
				$r = ['score' => $e['score'], 'reasons' => array_values(array_unique(array_merge($r['reasons'], $e['reasons'])))];
			}
		}
		$level = Detector::level($r['score'], (int)$c['observe_level'], (int)$c['freeze_level']);
		if ($level === 'ok') {
			return $r['score'];
		}
		$sample = $this->sample($uid, $client, $now - $win);
		$incident = $this->open($uid, $client, $now, $since, $r['score'], $r['reasons'], array_sum([$w['writes'], $w['renames'], $w['deletes'], $w['creates']]), $sample);

		if ($level === 'freeze' && $c['mode'] !== 'observe') {
			$this->freeze->freeze($uid, $c['mode'] === 'user' ? null : $client, implode(',', $r['reasons']), $r['score'], $now, $client === AttackDrill::CLIENT ? 'drill' : 'auto');
			$this->setStatus($incident['id'], 'frozen');
			if (($incident['new'] || $incident['status'] === 'open') && $client !== AttackDrill::CLIENT) {
				$this->alerts->incident($uid, $incident['id'], $r['score'], true, (string)$c['email'], (array)$this->find($incident['id']));
			}
		} elseif ($incident['new'] && $client !== AttackDrill::CLIENT) {
			$this->alerts->incident($uid, $incident['id'], $r['score'], false, (string)$c['email'], (array)$this->find($incident['id']));
		}
		return $r['score'];
	}

	/** data theft: mass downloads, bulk public links, mass sharing, wiping of the trash bin and of versions (no ransomware needed) */
	public function evaluateExfil(string $uid, string $client, int $now): void {
		$c = $this->config->all();
		if (!$c['enabled'] || !$c['exfil'] || $client === AttackDrill::CLIENT) {
			return;
		}
		$signals = $this->exfil->signals($uid, $client, $now);
		foreach ($signals as $s) {
			if ($s['score'] < (int)$c['observe_level']) {
				continue;
			}
			$mode = (string)$c['exfil_mode'];
			$freeze = $mode === 'client' && $s['score'] >= (int)$c['freeze_level'] && $s['kind'] !== Exfil::BULK_PUBLIC_LINKS;
			$revoke = $mode === 'revoke' && in_array($s['kind'], [Exfil::BULK_PUBLIC_LINKS, Exfil::MASS_EXTERNAL_SHARE], true);
			$since = (int)($s['window']['from'] ?? $now - 600);
			$inc = $this->open($uid, $client, $now, $since, $s['score'], [$s['kind']], max(1, (int)($s['evidence'][0]['distinctFiles'] ?? $s['evidence'][0]['links'] ?? 1)), []);
			$acted = false;
			if ($freeze) {
				$this->freeze->freeze($uid, $client, 'exfil:' . $s['kind'], $s['score'], $now);
				$this->setStatus($inc['id'], 'frozen');
				$acted = true;
			}
			if ($revoke) {
				$n = $this->links->revoke(array_map(fn ($l) => $l['id'], $this->links->links($uid, $since)));
				$this->chain->record('revoke_links', $uid, (string)$inc['id'], ['count' => $n, 'kind' => $s['kind']], $now);
				$acted = $acted || $n > 0;
			}
			if ($inc['new'] || ($acted && $inc['status'] === 'open')) {
				$this->alerts->incident($uid, $inc['id'], $s['score'], $acted, (string)$c['email'], (array)$this->find($inc['id']));
			}
		}
	}

	/** an incident that does not come from the detector (lockdown): returns its id */
	public function raise(string $uid, string $client, int $now, int $score, array $reasons, string $status): int {
		$i = $this->open($uid, $client, $now, $now - 60, $score, $reasons, 0, []);
		$this->setStatus($i['id'], $status);
		return $i['id'];
	}

	/** the owner touched a decoy file in the web interface: a warning (never a freeze), unless a real incident is already open */
	public function warnCanary(string $uid, string $client, int $now, string $path): void {
		$c = $this->config->all();
		if (!$c['enabled'] || in_array($uid, $c['excluded_users'], true)) {
			return;
		}
		$incident = $this->open($uid, $client, $now, $now - (int)$c['window'], (int)$c['observe_level'], ['canary_touched'], 1, [$path]);
		if ($incident['new']) {
			$this->alerts->incident($uid, $incident['id'], (int)$c['observe_level'], false, (string)$c['email']);
		}
	}

	private function sample(string $uid, string $client, int $since): array {
		$q = $this->db->getQueryBuilder();
		$q->select('path')->from('rw_journal')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('client', $q->createNamedParameter($client)))
			->andWhere($q->expr()->gte('ts', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->gt($q->createFunction('(flags & ' . (Journal::F_ENCRYPTED | Journal::F_RANSOM_NAME | Journal::F_CANARY) . ')'), $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')->setMaxResults(12);
		return array_map(fn ($r) => (string)$r['path'], $q->executeQuery()->fetchAll());
	}

	/** @return array{id:int,new:bool,status:string} */
	private function open(string $uid, string $client, int $now, int $since, int $score, array $reasons, int $files, array $sample): array {
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'status', 'score', 'reasons')->from('rw_incident')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->eq('client', $q->createNamedParameter($client)))->andWhere($q->expr()->in('status', $q->createNamedParameter(['open', 'frozen'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($q->expr()->gte('last_seen', $q->createNamedParameter(max($now - 900, $since), IQueryBuilder::PARAM_INT)))->orderBy('id', 'DESC')->setMaxResults(1);
		$row = $q->executeQuery()->fetch();
		if ($row) {
			$u = $this->db->getQueryBuilder();
			$u->update('rw_incident')->set('last_seen', $u->createNamedParameter($now, IQueryBuilder::PARAM_INT))->set('score', $u->createNamedParameter(max($score, (int)$row['score']), IQueryBuilder::PARAM_INT))
				->set('files', $u->createNamedParameter(max($files, 0), IQueryBuilder::PARAM_INT))->set('reasons', $u->createNamedParameter(mb_substr(implode(',', array_values(array_unique(array_merge($row['reasons'] === '' ? [] : explode(',', (string)$row['reasons']), $reasons)))), 0, 250)))
				->set('sample', $u->createNamedParameter(json_encode($sample)))->where($u->expr()->eq('id', $u->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
			return ['id' => (int)$row['id'], 'new' => false, 'status' => (string)$row['status']];
		}
		$ua = $this->db->getQueryBuilder();
		$ua->select('ua', 'ip', 'ts')->from('rw_journal')->where($ua->expr()->eq('uid', $ua->createNamedParameter($uid)))->andWhere($ua->expr()->eq('client', $ua->createNamedParameter($client)))->orderBy('id', 'DESC')->setMaxResults(1);
		$last = $ua->executeQuery()->fetch() ?: ['ua' => '', 'ip' => ''];
		// the attack began with the first suspicious event of the burst (else with the first event of the window)
		$started = $this->firstTs($uid, $client, $since, true) ?? $this->firstTs($uid, $client, $since, false) ?? $now;
		$i = $this->db->getQueryBuilder();
		$i->insert('rw_incident')->values(['uid' => $i->createNamedParameter($uid), 'client' => $i->createNamedParameter($client), 'ua' => $i->createNamedParameter((string)$last['ua']), 'ip' => $i->createNamedParameter((string)$last['ip']),
			'started' => $i->createNamedParameter($started, IQueryBuilder::PARAM_INT), 'last_seen' => $i->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'score' => $i->createNamedParameter($score, IQueryBuilder::PARAM_INT),
			'files' => $i->createNamedParameter($files, IQueryBuilder::PARAM_INT), 'reasons' => $i->createNamedParameter(implode(',', $reasons)), 'sample' => $i->createNamedParameter(json_encode($sample)), 'status' => $i->createNamedParameter('open')])->executeStatement();
		$id = $i->getLastInsertId();
		$this->chain->record('incident', $uid, (string)$id, ['client' => $client, 'score' => $score, 'reasons' => $reasons, 'files' => $files, 'started' => $started], $now);
		return ['id' => $id, 'new' => true, 'status' => 'open'];
	}

	/** start of the current burst: the first suspicious event that is not more than 2 minutes older than the newest one (older ones belong to something else) */
	private function firstTs(string $uid, string $client, int $since, bool $flagged): ?int {
		$base = function (IQueryBuilder $q) use ($uid, $client, $since, $flagged): IQueryBuilder {
			$q->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('client', $q->createNamedParameter($client)))
				->andWhere($q->expr()->gte('ts', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->isNull('op_id'));
			if ($flagged) {
				$q->andWhere($q->expr()->gt($q->createFunction('(flags & ' . (Journal::F_ENCRYPTED | Journal::F_RANSOM_NAME | Journal::F_NOTE | Journal::F_CANARY) . ')'), $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
			}
			return $q;
		};
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->max('ts'))->from('rw_journal');
		$last = $base($q)->executeQuery()->fetchOne();
		if ($last === false || $last === null) {
			return null;
		}
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->min('ts'))->from('rw_journal');
		$base($q)->andWhere($q->expr()->gte('ts', $q->createNamedParameter((int)$last - 120, IQueryBuilder::PARAM_INT)));
		$v = $q->executeQuery()->fetchOne();
		return $v === false || $v === null ? null : (int)$v;
	}

	public function setStatus(int $id, string $status, ?int $op = null): void {
		$inc = $this->find($id);
		if ($inc !== null && $inc['status'] !== $status) {
			$this->chain->record('incident_status', $inc['uid'], (string)$id, ['from' => $inc['status'], 'to' => $status, 'op' => $op]);
		}
		$q = $this->db->getQueryBuilder();
		$q->update('rw_incident')->set('status', $q->createNamedParameter($status));
		if ($op !== null) {
			$q->set('op_id', $q->createNamedParameter($op, IQueryBuilder::PARAM_INT));
		}
		$q->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function find(int $id): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_incident')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$r = $q->executeQuery()->fetch();
		return $r ? $this->shape($r) : null;
	}

	public function list(?string $uid, int $limit = 50): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_incident')->orderBy('id', 'DESC')->setMaxResults($limit);
		if ($uid !== null) {
			$q->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		}
		return array_map(fn ($r) => $this->shape($r), $q->executeQuery()->fetchAll());
	}

	private function shape(array $r): array {
		return ['id' => (int)$r['id'], 'uid' => (string)$r['uid'], 'client' => (string)$r['client'], 'ua' => (string)$r['ua'], 'ip' => (string)$r['ip'], 'started' => (int)$r['started'], 'lastSeen' => (int)$r['last_seen'],
			'score' => (int)$r['score'], 'files' => (int)$r['files'], 'reasons' => $r['reasons'] === '' ? [] : explode(',', (string)$r['reasons']), 'sample' => json_decode((string)$r['sample'], true) ?: [], 'status' => (string)$r['status'], 'opId' => $r['op_id'] === null ? null : (int)$r['op_id']];
	}
}
