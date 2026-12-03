<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * Security posture score 0-100 from facts collected elsewhere. Pure: no Nextcloud, no clock.
 * Every check has a weight and returns a fraction 0..1 of it. A fact that is null is "na" and leaves the denominator,
 * so a missing fact neither helps nor hurts. Texts are translation KEYS only (see docs/dev/exfil-posture.md).
 */
final class Posture {
	public const INSTANCE = 'instance';
	public const USER = 'user';

	/** id => [weight, scopes]. Weights sum to 121 on an instance, 40 for a user. */
	public const CHECKS = [
		'shield_mode' => [15, [self::INSTANCE]],
		'decoys' => [8, [self::INSTANCE]],
		'versions' => [10, [self::INSTANCE, self::USER]],
		'trash' => [6, [self::INSTANCE]],
		'retention' => [10, [self::INSTANCE]],
		'drill' => [8, [self::INSTANCE]],
		'cron' => [6, [self::INSTANCE]],
		'alert_email' => [5, [self::INSTANCE]],
		'webhook' => [3, [self::INSTANCE]],
		'twofactor' => [10, [self::INSTANCE, self::USER]],
		'app_passwords' => [6, [self::INSTANCE, self::USER]],
		'admin_count' => [4, [self::INSTANCE]],
		'public_links' => [8, [self::INSTANCE, self::USER]],
		'incidents_open' => [6, [self::INSTANCE, self::USER]],
		'frozen_accounts' => [3, [self::INSTANCE]],
		'lockdown' => [5, [self::INSTANCE]],
		'journal_integrity' => [8, [self::INSTANCE]],
	];

	/** a bad result here caps the score: protection is switched off or evidence is untrustworthy */
	public const CRITICAL = ['shield_mode', 'journal_integrity', 'lockdown'];
	public const CAP = 74;
	/** grade lower bounds */
	public const GRADES = ['A' => 90, 'B' => 80, 'C' => 65, 'D' => 50];
	public const OK_AT = 0.9;
	public const WARN_AT = 0.4;

	public const RETENTION_GOOD_DAYS = 30;
	public const RETENTION_BAD_DAYS = 7;
	public const DRILL_FRESH_DAYS = 30;
	public const DRILL_STALE_DAYS = 90;
	public const APP_PASSWORD_OLD_DAYS = 180;
	public const APP_PASSWORD_UNUSED_DAYS = 90;
	public const ADMINS_OK = 3;
	public const ADMINS_BAD = 6;

	/**
	 * @param array $facts see docs/dev/exfil-posture.md; absent or null = unknown
	 * @return array{score:int,grade:string,scope:string,capped:bool,confidence:float,checks:list<array>}
	 */
	public static function assess(array $facts, string $scope = self::INSTANCE): array {
		$scope = $scope === self::USER ? self::USER : self::INSTANCE;
		$checks = [];
		$got = $max = $seen = $total = 0.0;
		$capped = false;
		foreach (self::CHECKS as $id => [$weight, $scopes]) {
			if (!in_array($scope, $scopes, true)) {
				continue;
			}
			$total += $weight;
			$r = self::check($id, $facts);
			if ($r === null) {
				$checks[] = ['id' => $id, 'status' => 'na', 'weight' => $weight, 'points' => 0.0,
					'title' => "posture.$id.title", 'detail' => ['key' => 'posture.na.detail', 'params' => []], 'fix' => null];
				continue;
			}
			[$status, $frac, $params, $fix] = $r;
			$points = round($weight * $frac, 2);
			$got += $weight * $frac;
			$max += $weight;
			if ($status === 'bad' && in_array($id, self::CRITICAL, true)) {
				$capped = true;
			}
			$checks[] = ['id' => $id, 'status' => $status, 'weight' => $weight, 'points' => $points,
				'title' => "posture.$id.title", 'detail' => ['key' => "posture.$id.detail.$status", 'params' => $params],
				'fix' => $status === 'ok' ? null : $fix];
		}
		$score = $max > 0 ? (int)round(100 * $got / $max) : 0;
		if ($capped) {
			$score = min($score, self::CAP);
		}
		return ['score' => $score, 'grade' => $max > 0 ? self::grade($score) : 'F', 'scope' => $scope, 'capped' => $capped,
			'confidence' => $total > 0 ? round($max / $total, 2) : 0.0, 'checks' => $checks];
	}

	public static function grade(int $score): string {
		foreach (self::GRADES as $g => $min) {
			if ($score >= $min) {
				return $g;
			}
		}
		return 'F';
	}

	/**
	 * Trend from stored snapshots [{ts, score, checks?: list<{id,status}>|map id=>status}].
	 * @return array{points:list<array{ts:int,score:int}>,latest:?int,previous:?int,delta:int,direction:string,min:?int,max:?int,avg:?float,regressed:list<string>,improved:list<string>}
	 */
	public static function trend(array $snapshots): array {
		$s = array_values(array_filter($snapshots, fn ($x) => is_array($x) && isset($x['ts'], $x['score'])));
		usort($s, fn ($a, $b) => (int)$a['ts'] <=> (int)$b['ts']);
		$points = array_map(fn ($x) => ['ts' => (int)$x['ts'], 'score' => (int)$x['score']], $s);
		$n = count($points);
		$out = ['points' => $points, 'latest' => null, 'previous' => null, 'delta' => 0, 'direction' => 'flat',
			'min' => null, 'max' => null, 'avg' => null, 'regressed' => [], 'improved' => []];
		if ($n === 0) {
			return $out;
		}
		$scores = array_column($points, 'score');
		$out['latest'] = $scores[$n - 1];
		$out['min'] = min($scores);
		$out['max'] = max($scores);
		$out['avg'] = round(array_sum($scores) / $n, 1);
		if ($n >= 2) {
			$out['previous'] = $scores[$n - 2];
			$out['delta'] = $scores[$n - 1] - $scores[$n - 2];
			$out['direction'] = $out['delta'] >= 2 ? 'up' : ($out['delta'] <= -2 ? 'down' : 'flat');
			$rank = ['bad' => 0, 'warn' => 1, 'ok' => 2];
			$a = self::statusMap($s[$n - 2]['checks'] ?? []);
			$b = self::statusMap($s[$n - 1]['checks'] ?? []);
			foreach ($b as $id => $st) {
				if (isset($a[$id], $rank[$a[$id]], $rank[$st])) {
					if ($rank[$st] < $rank[$a[$id]]) {
						$out['regressed'][] = $id;
					} elseif ($rank[$st] > $rank[$a[$id]]) {
						$out['improved'][] = $id;
					}
				}
			}
		}
		return $out;
	}

	/** every translation key this class can emit (titles, details, fixes) */
	public static function translationKeys(): array {
		$keys = ['posture.na.detail'];
		foreach (array_keys(self::CHECKS) as $id) {
			foreach (['title', 'detail.ok', 'detail.warn', 'detail.bad', 'fix'] as $k) {
				$keys[] = "posture.$id.$k";
			}
		}
		return $keys;
	}

	// ---------------------------------------------------------------------------------------------------------------

	/** @return array{0:string,1:float,2:array,3:array}|null status, fraction of the weight, params, fix; null = na */
	private static function check(string $id, array $f): ?array {
		$fix = function (string $kind, ?string $key = null, mixed $value = null) use ($id): array {
			$r = ['kind' => $kind];
			if ($key !== null) {
				$r['key'] = $key;
				if ($kind === 'setting') {
					$r['value'] = $value;
				}
			}
			return $r + ['textKey' => "posture.$id.fix"];
		};
		$st = fn (float $frac): string => $frac >= self::OK_AT ? 'ok' : ($frac >= self::WARN_AT ? 'warn' : 'bad');
		switch ($id) {
			case 'shield_mode':
				$m = $f['shieldMode'] ?? null;
				$frac = ['freeze_account' => 1.0, 'freeze_device' => 0.9, 'warn' => 0.5, 'off' => 0.0][(string)$m] ?? null;
				return $frac === null ? null : [$st($frac), $frac, ['mode' => $m], $fix('setting', 'shield_mode', 'freeze_device')];
			case 'decoys':
				if (!isset($f['decoysEnabled'])) {
					return null;
				}
				return $f['decoysEnabled'] ? ['ok', 1.0, [], $fix('setting')] : ['bad', 0.0, [], $fix('setting', 'decoys_enabled', true)];
			case 'versions':
				$c = $f['coverage'] ?? null;
				$on = is_array($c) ? ($c['versionsEnabled'] ?? null) : null;
				$pct = is_array($c) && isset($c['filesWithVersionsPct']) ? max(0.0, min(100.0, (float)$c['filesWithVersionsPct'])) : null;
				if ($on === false) {
					return ['bad', 0.0, ['pct' => $pct], $fix('link', 'coverage')];
				}
				if ($on === null && $pct === null) {
					return null;
				}
				$frac = $pct === null ? 1.0 : $pct / 100;
				return [$st($frac), $frac, ['pct' => $pct === null ? null : (int)round($pct)], $fix('link', 'coverage')];
			case 'trash':
				$on = is_array($f['coverage'] ?? null) ? ($f['coverage']['trashEnabled'] ?? null) : null;
				if ($on === null) {
					return null;
				}
				return $on ? ['ok', 1.0, [], $fix('link', 'coverage')] : ['bad', 0.0, [], $fix('link', 'coverage')];
			case 'retention':
				$d = is_array($f['coverage'] ?? null) ? ($f['coverage']['retentionDays'] ?? null) : null;
				if ($d === null) {
					return null;
				}
				$d = max(0, (int)$d);
				$frac = min(1.0, $d / self::RETENTION_GOOD_DAYS);
				$status = $d >= self::RETENTION_GOOD_DAYS ? 'ok' : ($d >= self::RETENTION_BAD_DAYS ? 'warn' : 'bad');
				return [$status, $frac, ['days' => $d, 'target' => self::RETENTION_GOOD_DAYS], $fix('link', 'coverage')];
			case 'drill':
				if (!array_key_exists('lastDrill', $f) || $f['lastDrill'] === null) {
					return null;
				}
				$ld = $f['lastDrill'];
				$age = $ld['ageDays'] ?? null; // null inside the array = never run
				if ($age === null) {
					return ['bad', 0.0, ['days' => null], $fix('link', 'drill')];
				}
				$age = max(0, (int)$age);
				if (empty($ld['ok'])) {
					return ['bad', 0.0, ['days' => $age], $fix('link', 'drill')];
				}
				if ($age <= self::DRILL_FRESH_DAYS) {
					return ['ok', 1.0, ['days' => $age], $fix('link', 'drill')];
				}
				$frac = $age >= self::DRILL_STALE_DAYS ? 0.2 : 0.6;
				return [$age >= self::DRILL_STALE_DAYS ? 'bad' : 'warn', $frac, ['days' => $age], $fix('link', 'drill')];
			case 'cron':
				$frac = ['cron' => 1.0, 'webcron' => 0.8, 'ajax' => 0.0][$f['cronMode'] ?? ''] ?? null;
				return $frac === null ? null : [$frac >= 0.8 && $frac < self::OK_AT ? 'warn' : $st($frac), $frac, ['mode' => $f['cronMode']], $fix('setting', 'backgroundjobs_mode', 'cron')];
			case 'alert_email':
				if (!isset($f['alertEmailSet'])) {
					return null;
				}
				return $f['alertEmailSet'] ? ['ok', 1.0, [], $fix('setting')] : ['bad', 0.0, [], $fix('setting', 'alert_email', '')];
			case 'webhook':
				if (!isset($f['webhookSet'])) {
					return null;
				}
				return $f['webhookSet'] ? ['ok', 1.0, [], $fix('setting')] : ['warn', 0.5, [], $fix('setting', 'webhook_url', '')];
			case 'twofactor':
				if (!isset($f['twofactorPct'])) {
					return null;
				}
				$p = max(0.0, min(100.0, (float)$f['twofactorPct']));
				return [$st($p / 100), $p / 100, ['pct' => (int)round($p)], $fix('link', 'twofactor')];
			case 'app_passwords':
				$l = $f['appPasswords'] ?? null;
				if (!is_array($l)) {
					return null;
				}
				$stale = 0;
				foreach ($l as $p) {
					$age = (int)($p['ageDays'] ?? 0);
					$used = $p['lastUsedDays'] ?? null;
					if ($age >= self::APP_PASSWORD_OLD_DAYS || ($used === null ? $age >= 30 : (int)$used >= self::APP_PASSWORD_UNUSED_DAYS)) {
						$stale++;
					}
				}
				$frac = $l === [] ? 1.0 : 1 - $stale / count($l);
				return [$st($frac), $frac, ['total' => count($l), 'stale' => $stale], $fix('link', 'security')];
			case 'admin_count':
				if (!isset($f['adminCount'])) {
					return null;
				}
				$n = max(0, (int)$f['adminCount']);
				if ($n <= self::ADMINS_OK) {
					return ['ok', 1.0, ['count' => $n], $fix('manual')];
				}
				return $n <= self::ADMINS_BAD ? ['warn', 0.5, ['count' => $n], $fix('manual')] : ['bad', 0.0, ['count' => $n], $fix('manual')];
			case 'public_links':
				$p = $f['publicLinks'] ?? null;
				if (!is_array($p) || !isset($p['total'])) {
					return null;
				}
				$t = max(0, (int)$p['total']);
				if ($t === 0) {
					return ['ok', 1.0, ['total' => 0, 'noPassword' => 0, 'noExpiry' => 0], $fix('link', 'links')];
				}
				$np = min($t, max(0, (int)($p['noPassword'] ?? 0)));
				$ne = min($t, max(0, (int)($p['noExpiry'] ?? 0)));
				$frac = 1 - ($np + 0.5 * $ne) / (1.5 * $t);
				return [$st($frac), $frac, ['total' => $t, 'noPassword' => $np, 'noExpiry' => $ne], $fix('link', 'links')];
			case 'incidents_open':
				if (!isset($f['incidentsOpen'])) {
					return null;
				}
				$n = max(0, (int)$f['incidentsOpen']);
				$r = $n === 0 ? ['ok', 1.0] : ($n < 3 ? ['warn', 0.5] : ['bad', 0.0]);
				return [$r[0], $r[1], ['count' => $n], $fix('link', 'incidents')];
			case 'frozen_accounts':
				if (!isset($f['frozenAccounts'])) {
					return null;
				}
				$n = max(0, (int)$f['frozenAccounts']);
				return $n === 0 ? ['ok', 1.0, ['count' => 0], $fix('link', 'incidents')] : ['warn', 0.5, ['count' => $n], $fix('link', 'incidents')];
			case 'lockdown':
				if (!isset($f['lockdownActive'])) {
					return null;
				}
				return $f['lockdownActive'] ? ['bad', 0.0, [], $fix('link', 'incidents')] : ['ok', 1.0, [], $fix('link', 'incidents')];
			case 'journal_integrity':
				$frac = ['ok' => 1.0, 'unknown' => 0.5, 'broken' => 0.0][$f['journalIntegrity'] ?? ''] ?? null;
				if ($frac === null) {
					return null;
				}
				return [['ok' => 'ok', 'unknown' => 'warn', 'broken' => 'bad'][$f['journalIntegrity']], $frac, [], $fix('link', 'journal')];
		}
		return null;
	}

	/** @return array<string,string> */
	private static function statusMap(array $checks): array {
		$m = [];
		foreach ($checks as $k => $v) {
			if (is_array($v) && isset($v['id'], $v['status'])) {
				$m[(string)$v['id']] = (string)$v['status'];
			} elseif (is_string($v) && is_string($k)) {
				$m[$k] = $v;
			}
		}
		return $m;
	}
}
