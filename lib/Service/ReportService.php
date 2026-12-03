<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Rewind\Domain\Canary;
use OCA\Rewind\Domain\Report;

/** Incident report: everything about one attack on one page (timeline, affected files, key moments, what was undone). */
class ReportService {
	public function __construct(private Journal $journal, private FreezeService $freeze, private RewindService $rewind, private \OCP\IDBConnection $db) {
	}

	public function build(array $incident, int $now): array {
		$uid = $incident['uid'];
		$op = null;
		if ($incident['opId'] !== null) {
			foreach ($this->rewind->operations($uid, 200) as $o) {
				if ($o['id'] === $incident['opId']) {
					$op = $o;
				}
			}
		}
		$from = $incident['started'] - 600;
		$to = min($now, max($incident['lastSeen'], $op['created'] ?? 0) + 600);
		$rows = $this->journal->between($uid, $from, $to);
		$freezes = $this->freeze->history($uid, $from, $to);
		$attack = array_values(array_filter($rows, fn ($r) => $r['client'] === $incident['client'] && $r['op_id'] === null));
		$affected = Report::affected($rows, $incident['client']);
		$canaries = count(array_filter($affected, fn ($a) => Canary::isCanaryPath($a['path']) || Canary::isDerivative(basename($a['path']))));
		$moments = Report::moments($incident, $rows, $freezes, $op);
		// lockdowns of the account in this period are moments of the timeline too
		$ld = $this->db->getQueryBuilder();
		$ld->select('started', 'lifted')->from('rw_lockdown')->where($ld->expr()->eq('uid', $ld->createNamedParameter($uid)))->andWhere($ld->expr()->lte('started', $ld->createNamedParameter($to)))->orderBy('id', 'ASC');
		foreach ($ld->executeQuery()->fetchAll() as $l) {
			$moments[] = ['ts' => (int)$l['started'], 'what' => 'lockdown'];
			if ($l['lifted'] !== null) {
				$moments[] = ['ts' => (int)$l['lifted'], 'what' => 'lockdown_lifted'];
			}
		}
		usort($moments, fn ($a, $b) => $a['ts'] <=> $b['ts']);
		$tlFrom = $incident['started'] - 300;
		$tlTo = min($now, max($incident['lastSeen'], $op['created'] ?? 0) + 300);
		$byAction = ['create' => 0, 'write' => 0, 'rename' => 0, 'delete' => 0, 'copy' => 0];
		$flagged = 0;
		foreach ($attack as $r) {
			$byAction[$r['action']] = ($byAction[$r['action']] ?? 0) + 1;
			if ($r['flags'] > 0) {
				$flagged++;
			}
		}
		return [
			'incident' => $incident, 'generated' => $now, 'operation' => $op, 'freezes' => $freezes, 'moments' => $moments,
			'timeline' => Report::timeline($rows, $tlFrom, $tlTo, $tlTo - $tlFrom > 4 * 3600 ? 600 : 60),
			'affected' => $affected, 'affectedTotal' => count($affected), 'decoysHit' => $canaries,
			'stats' => ['events' => count($attack), 'flagged' => $flagged, 'byAction' => $byAction, 'timeToContain' => Report::timeToContain($moments),
				'duration' => max(0, $incident['lastSeen'] - $incident['started'])],
		];
	}
}
