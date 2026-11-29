<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * How far back can a rewind reach on this server? Rewind restores from versions and the trash bin, so their retention,
 * the background jobs and the age of the journal decide it. Pure functions: the facts are collected by CoverageService.
 */
final class Coverage {
	/** what we recommend: keep everything for at least 30 days, longer while there is space */
	public const RECOMMENDED = ['versions_retention_obligation' => '30, auto', 'trashbin_retention_obligation' => '30, auto', 'backgroundjobs_mode' => 'cron'];
	/** below this a rewind after a weekend attack can already fail */
	public const SHORT = 7;
	public const GOOD = 30;
	/** trash bin "auto": 30 days, earlier when space is needed */
	public const TRASH_AUTO_DAYS = 30;

	/**
	 * Parse a *_retention_obligation value like Nextcloud does ("auto", "D, auto", "auto, D", "D1, D2", "disabled").
	 * @return array{raw:string,valid:bool,disabled:bool,auto:bool,min:?int,max:?int}
	 *         min = kept at least D days, max = deleted after D days at the latest (null = no limit)
	 */
	public static function parseRetention(string $value): array {
		$raw = trim($value);
		$v = strtolower(str_replace(' ', '', $raw));
		$r = ['raw' => $raw, 'valid' => true, 'disabled' => false, 'auto' => true, 'min' => null, 'max' => null];
		if ($v === '' || $v === 'auto' || $v === 'auto,auto') {
			return $r;
		}
		if ($v === 'disabled') {
			return ['disabled' => true, 'auto' => false] + $r;
		}
		$p = explode(',', $v);
		if (count($p) !== 2) {
			return ['valid' => false] + $r;
		}
		[$a, $b] = $p;
		$num = fn (string $x): bool => preg_match('/^\d{1,5}$/', $x) === 1;
		if ($num($a) && $b === 'auto') {
			return ['min' => (int)$a] + $r;
		}
		if ($a === 'auto' && $num($b)) {
			return ['max' => (int)$b] + $r;
		}
		if ($num($a) && $num($b)) {
			// Nextcloud keeps at least the minimum: a maximum below it is raised to it
			return ['auto' => false, 'min' => (int)$a, 'max' => max((int)$a, (int)$b)] + $r;
		}
		return ['valid' => false] + $r;
	}

	/** days after which items are gone at the latest (null = no fixed limit) */
	public static function maxDays(array $policy, string $kind): ?int {
		if ($policy['disabled'] || !$policy['valid'] && $kind === 'versions') {
			return null;
		}
		if ($policy['max'] !== null) {
			return $policy['max'];
		}
		if ($kind === 'trash' && ($policy['min'] === null || !$policy['valid'])) {
			return self::TRASH_AUTO_DAYS;
		}
		return null;
	}

	/**
	 * @param array{versions_app:bool,trash_app:bool,versions:string,trash:string,cron_mode:string,last_cron:int,now:int} $f
	 * @return array{status:string,items:list<array{level:string,id:string,params:array<string,mixed>,fix:?string}>,reachDays:?int,versions:array,trash:array,recommended:array<string,string>}
	 */
	public static function evaluate(array $f): array {
		$items = [];
		$add = function (string $level, string $id, array $params = [], ?string $fix = null) use (&$items): void {
			$items[] = ['level' => $level, 'id' => $id, 'params' => $params, 'fix' => $fix];
		};
		$v = self::parseRetention($f['versions']);
		$t = self::parseRetention($f['trash']);
		$cfg = fn (string $k): string => "occ config:system:set $k --value=\"" . self::RECOMMENDED[$k] . '"';

		if (!$f['versions_app']) {
			$add('bad', 'versions_off', [], 'occ app:enable files_versions');
		}
		if (!$f['trash_app']) {
			$add('bad', 'trash_off', [], 'occ app:enable files_trashbin');
		}
		$vMax = self::maxDays($v, 'versions');
		$tMax = self::maxDays($t, 'trash');
		if ($f['versions_app']) {
			if (!$v['valid']) {
				$add('warn', 'versions_invalid', ['value' => $v['raw']], $cfg('versions_retention_obligation'));
			} elseif ($vMax !== null && $vMax < self::SHORT) {
				$add('bad', 'versions_short', ['days' => $vMax], $cfg('versions_retention_obligation'));
			} elseif ($vMax !== null && $vMax < self::GOOD) {
				$add('warn', 'versions_short', ['days' => $vMax], $cfg('versions_retention_obligation'));
			} elseif ($v['auto'] && $v['min'] === null) {
				$add('info', 'versions_thinned', [], $cfg('versions_retention_obligation'));
			} else {
				$add('ok', 'versions_ok', ['value' => $v['raw'] === '' ? 'auto' : $v['raw']]);
			}
		}
		if ($f['trash_app']) {
			if (!$t['valid']) {
				$add('warn', 'trash_invalid', ['value' => $t['raw']], $cfg('trashbin_retention_obligation'));
			} elseif ($tMax !== null && $tMax < self::SHORT) {
				$add('bad', 'trash_short', ['days' => $tMax], $cfg('trashbin_retention_obligation'));
			} elseif ($tMax !== null && $tMax < self::GOOD) {
				$add('warn', 'trash_short', ['days' => $tMax], $cfg('trashbin_retention_obligation'));
			} elseif ($t['min'] === null && !$t['disabled'] && $t['max'] === null) {
				$add('info', 'trash_auto', ['days' => self::TRASH_AUTO_DAYS], $cfg('trashbin_retention_obligation'));
			} else {
				$add('ok', 'trash_ok', ['value' => $t['raw'] === '' ? 'auto' : $t['raw']]);
			}
		}
		$mode = $f['cron_mode'] === '' ? 'ajax' : $f['cron_mode'];
		if ($mode !== 'cron') {
			$add('warn', 'cron_mode', ['mode' => $mode], 'occ background:cron');
		} elseif ($f['last_cron'] > 0 && $f['now'] - $f['last_cron'] > 86400) {
			$add('warn', 'cron_stale', ['hours' => intdiv($f['now'] - $f['last_cron'], 3600)], null);
		} else {
			$add('ok', 'cron_ok');
		}

		$levels = array_column($items, 'level');
		$status = in_array('bad', $levels, true) ? 'bad' : (in_array('warn', $levels, true) ? 'warn' : 'ok');
		$reach = !$f['versions_app'] || !$f['trash_app'] ? 0 : self::minNullable($vMax, $tMax);
		return ['status' => $status, 'items' => $items, 'reachDays' => $reach, 'versions' => $v, 'trash' => $t, 'recommended' => self::RECOMMENDED];
	}

	/**
	 * One account: share of files with at least one older version and how far back a rewind can go.
	 * @param int $files files in the account
	 * @param int $withHistory files that have at least one older version
	 * @param ?int $journalFrom first journal entry (a rewind cannot go back before the journal starts)
	 * @param ?int $policyDays server limit (Coverage::evaluate reachDays), null = none
	 * @return array{files:int,withHistory:int,pct:?int,reachFrom:?int,reachDays:?int}
	 */
	public static function user(int $files, int $withHistory, ?int $journalFrom, ?int $policyDays, int $now): array {
		$pct = $files > 0 ? (int)round(100 * min($withHistory, $files) / $files) : null;
		$from = $journalFrom;
		if ($from !== null && $policyDays !== null) {
			$from = max($from, $now - $policyDays * 86400);
		}
		return ['files' => $files, 'withHistory' => $withHistory, 'pct' => $pct, 'reachFrom' => $from, 'reachDays' => $from === null ? null : intdiv(max(0, $now - $from), 86400)];
	}

	/** "home::alice" / "object::user:alice" -> "alice" */
	public static function storageUser(string $storageId): ?string {
		return preg_match('/^(?:home::|object::user:)(.+)$/', $storageId, $m) === 1 ? $m[1] : null;
	}

	private static function minNullable(?int $a, ?int $b): ?int {
		if ($a === null) {
			return $b;
		}
		return $b === null ? $a : min($a, $b);
	}
}
