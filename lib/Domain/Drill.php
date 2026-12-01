<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * Restore drill: proves that a rewind would work, without changing anything. A sample of files is read back from their
 * oldest kept version (and a few items from the trash bin), byte by byte, and judged. Pure functions: the probing is done
 * by DrillService.
 */
final class Drill {
	public const SAMPLE = 24;
	public const TRASH_SAMPLE = 6;
	/** the drill runs weekly; a result older than this is stale */
	public const STALE = 9 * 86400;

	/**
	 * Pick up to $n distinct candidates, preferring files that changed recently (they matter most in an attack) and
	 * filling up with others. Deterministic for a seed, so a run can be reproduced.
	 * @param list<array{id:int,path:string,changed:bool}> $candidates
	 * @return list<array{id:int,path:string,changed:bool}>
	 */
	public static function pick(array $candidates, int $n, int $seed): array {
		$seen = [];
		$changed = [];
		$other = [];
		foreach ($candidates as $c) {
			if (isset($seen[$c['id']]) || Canary::isCanaryPath($c['path']) || Signals::ransomName(basename($c['path'])) || Signals::ransomNote(basename($c['path']))) {
				continue;
			}
			$seen[$c['id']] = true;
			if ($c['changed']) {
				$changed[] = $c;
			} else {
				$other[] = $c;
			}
		}
		$mt = mt_rand();
		mt_srand($seed);
		shuffle($changed);
		shuffle($other);
		mt_srand($mt);
		$takeChanged = min(count($changed), max(intdiv($n * 2, 3), $n - count($other)));
		return array_slice(array_merge(array_slice($changed, 0, $takeChanged), $other), 0, $n);
	}

	/**
	 * Judge one probe.
	 * @param array{kind:string,error?:?string,read?:int,size?:int,path?:string,head?:string,versions?:int} $p
	 *        kind = version (oldest version read back) | current (file without versions) | trash (item in the trash bin)
	 * @return string ok | no_history | unreadable | size_mismatch | encrypted
	 */
	public static function judge(array $p): string {
		if (($p['error'] ?? null) !== null) {
			return 'unreadable';
		}
		if ($p['kind'] === 'current') {
			return 'no_history';
		}
		if (($p['size'] ?? -1) >= 0 && ($p['read'] ?? 0) !== ($p['size'] ?? 0)) {
			return 'size_mismatch';
		}
		if (Snapshot::fingerprint($p['path'] ?? '', $p['head'] ?? '')['encrypted']) {
			return 'encrypted';
		}
		return 'ok';
	}

	/**
	 * @param list<array{outcome:string,kind:string,ts?:?int}> $results
	 * @return array{sampled:int,ok:int,bad:int,neutral:int,score:?int,level:string,oldest:?int,byOutcome:array<string,int>}
	 *         score = share of the testable files that came back clean; level good | warn | bad | none
	 */
	public static function summary(array $results): array {
		$by = ['ok' => 0, 'no_history' => 0, 'unreadable' => 0, 'size_mismatch' => 0, 'encrypted' => 0];
		$oldest = null;
		foreach ($results as $r) {
			$by[$r['outcome']] = ($by[$r['outcome']] ?? 0) + 1;
			if ($r['outcome'] === 'ok' && $r['kind'] === 'version' && ($r['ts'] ?? null) !== null) {
				$oldest = $oldest === null ? (int)$r['ts'] : min($oldest, (int)$r['ts']);
			}
		}
		$ok = $by['ok'];
		$bad = $by['unreadable'] + $by['size_mismatch'] + $by['encrypted'];
		$score = $ok + $bad === 0 ? null : (int)round(100 * $ok / ($ok + $bad));
		return ['sampled' => count($results), 'ok' => $ok, 'bad' => $bad, 'neutral' => $by['no_history'], 'score' => $score, 'level' => self::level($score), 'oldest' => $oldest, 'byOutcome' => $by];
	}

	public static function level(?int $score): string {
		if ($score === null) {
			return 'none';
		}
		return $score >= 95 ? 'good' : ($score >= 80 ? 'warn' : 'bad');
	}
}
