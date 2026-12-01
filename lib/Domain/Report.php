<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * Incident report: turns the journal rows around an attack into a minute by minute timeline, a list of affected
 * files and the key moments (first suspicious change, detection, freeze, rewind). Pure functions.
 */
final class Report {
	public const FLAG_ENCRYPTED = 1;
	public const FLAG_RANSOM_NAME = 2;
	public const FLAG_NOTE = 4;
	public const FLAG_CANARY = 8;

	/**
	 * @param list<array{ts:int,action:string,path:string,old_path?:?string,flags:int,client:string,op_id?:?int}> $rows
	 * @return list<array{ts:int,total:int,flagged:int,create:int,write:int,rename:int,delete:int,copy:int,rewind:int}> one entry per $bucket seconds
	 */
	public static function timeline(array $rows, int $from, int $to, int $bucket = 60): array {
		$bucket = max(1, $bucket);
		$from = intdiv($from, $bucket) * $bucket;
		$n = max(0, intdiv(max($to, $from) - $from, $bucket));
		if ($n > 2000) {
			$bucket = (int)ceil(($to - $from) / 2000);
			$n = intdiv($to - $from, $bucket);
		}
		$out = [];
		for ($k = 0; $k <= $n; $k++) {
			$out[$k] = ['ts' => $from + $k * $bucket, 'total' => 0, 'flagged' => 0, 'create' => 0, 'write' => 0, 'rename' => 0, 'delete' => 0, 'copy' => 0, 'rewind' => 0];
		}
		foreach ($rows as $r) {
			$k = intdiv((int)$r['ts'] - $from, $bucket);
			if ($k < 0 || $k > $n) {
				continue;
			}
			if (($r['op_id'] ?? null) !== null) {
				$out[$k]['rewind']++;
				continue;
			}
			$out[$k]['total']++;
			$a = (string)$r['action'];
			if (isset($out[$k][$a]) && $a !== 'ts') {
				$out[$k][$a]++;
			}
			if ((int)$r['flags'] > 0) {
				$out[$k]['flagged']++;
			}
		}
		return array_values($out);
	}

	/** human readable signals of one row */
	public static function signals(int $flags): array {
		$s = [];
		foreach ([self::FLAG_ENCRYPTED => 'encrypted_content', self::FLAG_RANSOM_NAME => 'ransom_names', self::FLAG_NOTE => 'ransom_note', self::FLAG_CANARY => 'canary'] as $bit => $name) {
			if (($flags & $bit) !== 0) {
				$s[] = $name;
			}
		}
		return $s;
	}

	/**
	 * Files touched by the attacking device (no rewind events), newest first, flagged ones first.
	 * @return list<array{path:string,action:string,ts:int,signals:list<string>,old_path:?string}>
	 */
	public static function affected(array $rows, string $client, int $limit = 500): array {
		$by = [];
		foreach ($rows as $r) {
			if (($r['op_id'] ?? null) !== null || (string)$r['client'] !== $client) {
				continue;
			}
			$p = (string)$r['path'];
			$prev = $by[$p] ?? null;
			$sig = self::signals((int)$r['flags']);
			if ($prev === null || (int)$r['ts'] >= $prev['ts']) {
				$by[$p] = ['path' => $p, 'action' => (string)$r['action'], 'ts' => (int)$r['ts'], 'signals' => array_values(array_unique(array_merge($prev['signals'] ?? [], $sig))), 'old_path' => $r['old_path'] ?? null];
			} else {
				$by[$p]['signals'] = array_values(array_unique(array_merge($prev['signals'], $sig)));
			}
		}
		$list = array_values($by);
		usort($list, fn ($a, $b) => (count($b['signals']) > 0) <=> (count($a['signals']) > 0) ?: $b['ts'] <=> $a['ts']);
		return array_slice($list, 0, $limit);
	}

	/**
	 * Key moments, oldest first.
	 * @param array $incident shape of IncidentService
	 * @param list<array{started:int,ended:?int,client:?string}> $freezes
	 * @param ?array $op rewind operation (created, counts, status) that closed the incident
	 * @return list<array{ts:int,what:string,n?:int}>
	 */
	public static function moments(array $incident, array $rows, array $freezes, ?array $op): array {
		$m = [];
		$firstAny = null;
		$firstFlag = null;
		foreach ($rows as $r) {
			if (($r['op_id'] ?? null) !== null || (string)$r['client'] !== (string)$incident['client']) {
				continue;
			}
			$ts = (int)$r['ts'];
			$firstAny = $firstAny === null ? $ts : min($firstAny, $ts);
			if ((int)$r['flags'] > 0) {
				$firstFlag = $firstFlag === null ? $ts : min($firstFlag, $ts);
			}
		}
		if ($firstAny !== null) {
			$m[] = ['ts' => $firstAny, 'what' => 'first_change'];
		}
		if ($firstFlag !== null) {
			$m[] = ['ts' => $firstFlag, 'what' => 'first_suspicious'];
		}
		$m[] = ['ts' => (int)$incident['started'], 'what' => 'attack_start'];
		foreach ($freezes as $f) {
			$m[] = ['ts' => (int)$f['started'], 'what' => $f['client'] === null || $f['client'] === '' ? 'frozen_account' : 'frozen_device'];
			if ($f['ended'] !== null) {
				$m[] = ['ts' => (int)$f['ended'], 'what' => 'unfrozen'];
			}
		}
		$m[] = ['ts' => (int)$incident['lastSeen'], 'what' => 'last_seen'];
		if ($op !== null) {
			$m[] = ['ts' => (int)$op['created'], 'what' => 'rewound', 'n' => array_sum($op['counts'] ?? [])];
		}
		usort($m, fn ($a, $b) => $a['ts'] <=> $b['ts']);
		return $m;
	}

	/** seconds from the first suspicious change to the first freeze (null when nothing was frozen) */
	public static function timeToContain(array $moments): ?int {
		$start = null;
		foreach ($moments as $x) {
			if (in_array($x['what'], ['first_suspicious', 'attack_start'], true)) {
				$start = $start === null ? $x['ts'] : min($start, $x['ts']);
			}
			if (in_array($x['what'], ['frozen_device', 'frozen_account'], true) && $start !== null) {
				return max(0, $x['ts'] - $start);
			}
		}
		return null;
	}
}
