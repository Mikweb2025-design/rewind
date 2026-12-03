<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * Data theft and recovery destruction over an event stream of ONE account (and normally one device).
 * Pure and deterministic: same events + baseline + options give the same signals. The caller collects the events.
 *
 * Event: {ts:int, type: download|share_create|share_public_create|trash_empty|version_delete|file_delete, path:string,
 *         bytes?:int, count?:int (items covered by this one event), isSync?:bool, ranged?:bool,
 *         external?:bool (share_create: recipient outside the instance), hasPassword?:bool, hasExpiry?:bool}
 * A download with count > 1 is an archive (folder zip): one request, counted with a low weight.
 */
final class Exfil {
	public const TYPES = ['download', 'share_create', 'share_public_create', 'trash_empty', 'version_delete', 'file_delete'];

	public const MASS_DOWNLOAD = 'mass_download';
	public const BULK_PUBLIC_LINKS = 'bulk_public_links';
	public const MASS_EXTERNAL_SHARE = 'mass_external_share';
	public const TRASH_PURGE = 'trash_purge';
	public const VERSION_PURGE = 'version_purge';
	public const RECOVERY_DESTRUCTION = 'recovery_destruction';

	public const DEFAULTS = [
		// mass download: sliding window, thresholds = max(floor, multiplier * what this account usually does in that window)
		'download_window' => 900,
		'download_min_files' => 100,
		'download_min_bytes' => 524288000, // 500 MiB
		'download_multiplier' => 5.0,
		'download_files_bytes_floor' => 0.1, // files alone need at least 10% of the byte threshold: 200 tiny files are no theft
		'archive_weight' => 0.25, // one file inside a zip download counts this much
		'ranged_max_bytes' => 1048576, // ranged reads up to this size are client sync noise
		'download_base' => 40,
		// public links
		'links_window' => 600,
		'links_min' => 10,
		'links_multiplier' => 2.0, // x typicalSharesPerDay
		'link_unprotected_weight' => 2.0, // no password and no expiry
		'link_half_weight' => 1.5, // one of the two missing
		'links_base' => 45,
		// external shares
		'external_window' => 600,
		'external_min' => 10,
		'external_base' => 40,
		// recovery destruction
		'purge_window' => 3600,
		'trash_min' => 200,
		'versions_min' => 500,
		'delete_min' => 100,
		'purge_base' => 55,
		'destruction_min_score' => 85,
		// scoring
		'per_doubling' => 15,
		'freeze_score' => 70,
		'escalate_min' => 20,
	];

	/**
	 * Learn what this account normally does from a history of events (same shape as analyze()).
	 * Sync/ranged downloads are ignored. 75th percentile of the busy hours / days, so one heavy day does not shift it much.
	 * @return array{typicalDownloadsPerHour:int,typicalBytesPerHour:int,typicalSharesPerDay:int}
	 */
	public static function baseline(array $history, array $options = []): array {
		$o = $options + self::DEFAULTS;
		$files = $bytes = $shares = [];
		$seen = [];
		foreach (self::normalize($history) as $e) {
			if ($e['type'] === 'download') {
				if (self::noise($e, $o)) {
					continue;
				}
				$h = intdiv($e['ts'], 3600);
				$k = $h . '|' . $e['path'];
				if ($e['count'] > 1) {
					$files[$h] = ($files[$h] ?? 0) + (int)round($e['count'] * $o['archive_weight']);
				} elseif (!isset($seen[$k])) {
					$seen[$k] = true;
					$files[$h] = ($files[$h] ?? 0) + 1;
				}
				$bytes[$h] = ($bytes[$h] ?? 0) + $e['bytes'];
			} elseif ($e['type'] === 'share_create' || $e['type'] === 'share_public_create') {
				$d = intdiv($e['ts'], 86400);
				$shares[$d] = ($shares[$d] ?? 0) + 1;
			}
		}
		return [
			'typicalDownloadsPerHour' => self::p75($files),
			'typicalBytesPerHour' => self::p75($bytes),
			'typicalSharesPerDay' => self::p75($shares),
		];
	}

	/**
	 * @param list<array> $events events of one account/device
	 * @param array $baseline see baseline()
	 * @return list<array{kind:string,score:int,window:array{from:int,to:int},evidence:list<array>,suggestedAction:string}>
	 *         sorted by score desc, then kind
	 */
	public static function analyze(array $events, array $baseline = [], array $options = []): array {
		$o = array_replace(self::DEFAULTS, $options);
		$b = $baseline + ['typicalDownloadsPerHour' => 0, 'typicalBytesPerHour' => 0, 'typicalSharesPerDay' => 0];
		$ev = self::normalize($events);
		$signals = [];

		foreach ([
			self::massDownload($ev, $b, $o),
			self::bulkPublicLinks($ev, $b, $o),
			self::massExternalShare($ev, $o),
		] as $s) {
			if ($s !== null) {
				$signals[] = $s;
			}
		}
		$purge = self::purges($ev, $o);
		foreach ($purge as $s) {
			$signals[] = $s;
		}
		usort($signals, fn ($a, $b) => [$b['score'], $a['kind']] <=> [$a['score'], $b['kind']]);
		return $signals;
	}

	/**
	 * Raise a ransomware score (Detector::score) when recovery points are being destroyed at the same time:
	 * attackers encrypt AND wipe versions/trash so that nothing can be rewound.
	 * @param list<array> $signals output of analyze()
	 * @return array{score:int,escalated:bool,reasons:list<string>}
	 */
	public static function escalate(int $ransomScore, array $signals, array $options = []): array {
		$o = array_replace(self::DEFAULTS, $options);
		$kinds = [];
		foreach ($signals as $s) {
			$kinds[$s['kind']] = $s['score'];
		}
		$score = $ransomScore;
		$reasons = [];
		if ($ransomScore >= $o['escalate_min']) {
			if (isset($kinds[self::RECOVERY_DESTRUCTION])) {
				$score += (int)round($kinds[self::RECOVERY_DESTRUCTION] * 0.4);
				$reasons[] = 'recovery_destruction';
				if ($ransomScore >= Detector::OBSERVE) {
					$score = max($score, 90);
				} else {
					$score = max($score, Detector::FREEZE);
				}
			} elseif (isset($kinds[self::TRASH_PURGE]) || isset($kinds[self::VERSION_PURGE])) {
				$score += 10;
				$reasons[] = 'recovery_purge';
			}
		}
		$score = min(100, $score);
		return ['score' => $score, 'escalated' => $score > $ransomScore, 'reasons' => $reasons];
	}

	// ---------------------------------------------------------------------------------------------------------------

	private static function massDownload(array $ev, array $b, array $o): ?array {
		$win = (int)$o['download_window'];
		$fileThr = max((float)$o['download_min_files'], $o['download_multiplier'] * $b['typicalDownloadsPerHour'] * $win / 3600);
		$byteThr = max((float)$o['download_min_bytes'], $o['download_multiplier'] * $b['typicalBytesPerHour'] * $win / 3600);
		$dl = array_values(array_filter($ev, fn ($e) => $e['type'] === 'download' && !self::noise($e, $o)));
		if ($dl === []) {
			return null;
		}
		$best = null;
		$paths = [];
		$archive = 0;
		$bytes = 0;
		$lo = 0;
		foreach ($dl as $hi => $e) {
			if ($e['count'] > 1) {
				$archive += $e['count'];
			} else {
				$paths[$e['path']] = ($paths[$e['path']] ?? 0) + 1;
			}
			$bytes += $e['bytes'];
			while ($e['ts'] - $dl[$lo]['ts'] > $win) {
				$x = $dl[$lo];
				if ($x['count'] > 1) {
					$archive -= $x['count'];
				} elseif (--$paths[$x['path']] === 0) {
					unset($paths[$x['path']]);
				}
				$bytes -= $x['bytes'];
				$lo++;
			}
			$files = count($paths) + $o['archive_weight'] * $archive;
			$fr = $files / $fileThr;
			$br = $bytes / $byteThr;
			$hit = ($fr >= 1 && $br >= $o['download_files_bytes_floor']) || ($br >= 1 && $files >= 10);
			if (!$hit) {
				continue;
			}
			$ratio = max($fr, $br);
			$score = self::ramp($ratio, (int)$o['download_base'], $o);
			if ($best === null || $score > $best['score']) {
				$best = ['score' => $score, 'lo' => $lo, 'hi' => $hi, 'files' => $files, 'bytes' => $bytes, 'ratio' => $ratio, 'distinct' => count($paths), 'archive' => $archive];
			}
		}
		if ($best === null) {
			return null;
		}
		$slice = array_slice($dl, $best['lo'], $best['hi'] - $best['lo'] + 1);
		return self::signal(self::MASS_DOWNLOAD, $best['score'], $slice, [
			['distinctFiles' => $best['distinct'], 'archiveFiles' => $best['archive'], 'bytes' => $best['bytes'],
				'fileThreshold' => (int)ceil($fileThr), 'byteThreshold' => (int)ceil($byteThr), 'ratio' => round($best['ratio'], 2)],
			['samplePaths' => self::sample($slice)],
		], $o, 'warn');
	}

	private static function bulkPublicLinks(array $ev, array $b, array $o): ?array {
		$thr = max((float)$o['links_min'], $o['links_multiplier'] * $b['typicalSharesPerDay']);
		$links = array_values(array_filter($ev, fn ($e) => $e['type'] === 'share_public_create'));
		$w = fn (array $e): float => (!$e['hasPassword'] && !$e['hasExpiry']) ? $o['link_unprotected_weight']
			: ((!$e['hasPassword'] || !$e['hasExpiry']) ? $o['link_half_weight'] : 1.0);
		$best = self::bestWindow($links, (int)$o['links_window'], $w, $thr, (int)$o['links_base'], $o);
		if ($best === null) {
			return null;
		}
		$slice = $best['slice'];
		$noPw = count(array_filter($slice, fn ($e) => !$e['hasPassword']));
		$noExp = count(array_filter($slice, fn ($e) => !$e['hasExpiry']));
		return self::signal(self::BULK_PUBLIC_LINKS, $best['score'], $slice, [
			['links' => count($slice), 'noPassword' => $noPw, 'noExpiry' => $noExp, 'weighted' => round($best['sum'], 2), 'threshold' => round($thr, 2)],
			['samplePaths' => self::sample($slice)],
		], $o, 'revoke_links', 'revoke_links');
	}

	private static function massExternalShare(array $ev, array $o): ?array {
		$ext = array_values(array_filter($ev, fn ($e) => $e['type'] === 'share_create' && $e['external']));
		$best = self::bestWindow($ext, (int)$o['external_window'], fn () => 1.0, (float)$o['external_min'], (int)$o['external_base'], $o);
		if ($best === null) {
			return null;
		}
		return self::signal(self::MASS_EXTERNAL_SHARE, $best['score'], $best['slice'], [
			['shares' => count($best['slice']), 'threshold' => (int)$o['external_min']],
			['samplePaths' => self::sample($best['slice'])],
		], $o, 'warn');
	}

	/** @return list<array> trash_purge, version_purge, recovery_destruction */
	private static function purges(array $ev, array $o): array {
		$win = (int)$o['purge_window'];
		$trash = array_values(array_filter($ev, fn ($e) => $e['type'] === 'trash_empty'));
		$vers = array_values(array_filter($ev, fn ($e) => $e['type'] === 'version_delete'));
		$dels = array_values(array_filter($ev, fn ($e) => $e['type'] === 'file_delete'));
		$cnt = fn (array $e): float => (float)max(1, $e['count']);
		$bt = self::bestWindow($trash, $win, $cnt, (float)$o['trash_min'], (int)$o['purge_base'], $o);
		$bv = self::bestWindow($vers, $win, $cnt, (float)$o['versions_min'], (int)$o['purge_base'], $o);
		$out = [];
		if ($bt !== null) {
			$out[] = self::signal(self::TRASH_PURGE, $bt['score'], $bt['slice'], [['filesPurged' => (int)$bt['sum'], 'threshold' => (int)$o['trash_min']]], $o, 'warn');
		}
		if ($bv !== null) {
			$out[] = self::signal(self::VERSION_PURGE, $bv['score'], $bv['slice'], [['versionsDeleted' => (int)$bv['sum'], 'threshold' => (int)$o['versions_min']]], $o, 'warn');
		}
		// recovery destruction: both recovery stores wiped, or one wiped hard (>= 3x) together with mass deletion
		$bd = self::bestWindow($dels, $win, $cnt, (float)$o['delete_min'], 0, $o);
		$hard = fn (?array $x, int $min): bool => $x !== null && $x['sum'] >= 3 * $min;
		$near = function (?array $x, ?array $y) use ($win): bool {
			if ($x === null || $y === null) {
				return false;
			}
			$xf = $x['slice'][0]['ts'];
			$xt = $x['slice'][count($x['slice']) - 1]['ts'];
			$yf = $y['slice'][0]['ts'];
			$yt = $y['slice'][count($y['slice']) - 1]['ts'];
			return max($xf, $yf) - min($xt, $yt) <= $win;
		};
		$destroy = $near($bt, $bv)
			|| ($near($bd, $bt) && $hard($bt, (int)$o['trash_min']))
			|| ($near($bd, $bv) && $hard($bv, (int)$o['versions_min']));
		if ($destroy) {
			$parts = array_values(array_filter([$bt, $bv, $near($bd, $bt) || $near($bd, $bv) ? $bd : null]));
			$slice = [];
			foreach ($parts as $p) {
				$slice = array_merge($slice, $p['slice']);
			}
			usort($slice, fn ($a, $b) => $a['ts'] <=> $b['ts']);
			$score = max((int)$o['destruction_min_score'], max(array_map(fn ($p) => $p['score'], array_filter([$bt, $bv]))) + 10);
			if ($bd !== null && ($near($bd, $bt) || $near($bd, $bv))) {
				$score += 5;
			}
			$out[] = self::signal(self::RECOVERY_DESTRUCTION, min(100, $score), $slice, [[
				'filesPurged' => (int)($bt['sum'] ?? 0), 'versionsDeleted' => (int)($bv['sum'] ?? 0), 'filesDeleted' => (int)($bd['sum'] ?? 0),
			]], $o, 'freeze');
		}
		return $out;
	}

	/**
	 * Heaviest window by summed weight; null when no window reaches the threshold.
	 * @param list<array> $evs sorted by ts
	 * @return array{score:int,sum:float,slice:list<array>}|null
	 */
	private static function bestWindow(array $evs, int $win, callable $weight, float $thr, int $base, array $o): ?array {
		$best = null;
		$sum = 0.0;
		$lo = 0;
		foreach ($evs as $hi => $e) {
			$sum += $weight($e);
			while ($e['ts'] - $evs[$lo]['ts'] > $win) {
				$sum -= $weight($evs[$lo]);
				$lo++;
			}
			if ($sum + 1e-9 >= $thr && $thr > 0) {
				$score = self::ramp($sum / $thr, $base, $o);
				if ($best === null || $score > $best['score'] || ($score === $best['score'] && $sum > $best['sum'])) {
					$best = ['score' => $score, 'sum' => $sum, 'lo' => $lo, 'hi' => $hi];
				}
			}
		}
		if ($best === null) {
			return null;
		}
		return ['score' => $best['score'], 'sum' => $best['sum'], 'slice' => array_slice($evs, $best['lo'], $best['hi'] - $best['lo'] + 1)];
	}

	/** base at the threshold, +per_doubling for every doubling of it, cap 100 */
	private static function ramp(float $ratio, int $base, array $o): int {
		$ratio = max(1.0, $ratio);
		return (int)min(100, round($base + $o['per_doubling'] * log($ratio, 2)));
	}

	private static function signal(string $kind, int $score, array $slice, array $evidence, array $o, string $action, ?string $always = null): array {
		$action = $always ?? ($score >= $o['freeze_score'] ? ($action === 'warn' ? 'freeze' : $action) : $action);
		return [
			'kind' => $kind,
			'score' => $score,
			'window' => ['from' => $slice[0]['ts'], 'to' => $slice[count($slice) - 1]['ts']],
			'evidence' => $evidence,
			'suggestedAction' => $action,
		];
	}

	private static function sample(array $slice, int $n = 5): array {
		return array_slice(array_values(array_unique(array_map(fn ($e) => $e['path'], $slice))), 0, $n);
	}

	/** desktop client sync pattern: flagged by the caller, or small ranged reads */
	private static function noise(array $e, array $o): bool {
		return $e['isSync'] || ($e['ranged'] && $e['bytes'] <= $o['ranged_max_bytes']);
	}

	/** @return list<array{ts:int,type:string,path:string,bytes:int,count:int,isSync:bool,ranged:bool,external:bool,hasPassword:bool,hasExpiry:bool}> */
	private static function normalize(array $events): array {
		$out = [];
		foreach (array_values($events) as $i => $e) {
			if (!is_array($e) || !in_array($e['type'] ?? null, self::TYPES, true) || !isset($e['ts'])) {
				continue;
			}
			$out[] = [
				'ts' => (int)$e['ts'], 'type' => $e['type'], 'path' => (string)($e['path'] ?? ''),
				'bytes' => max(0, (int)($e['bytes'] ?? 0)), 'count' => max(1, (int)($e['count'] ?? 1)),
				'isSync' => !empty($e['isSync']), 'ranged' => !empty($e['ranged']), 'external' => !empty($e['external']),
				'hasPassword' => !empty($e['hasPassword']), 'hasExpiry' => !empty($e['hasExpiry']), '_i' => $i,
			];
		}
		usort($out, fn ($a, $b) => [$a['ts'], $a['_i']] <=> [$b['ts'], $b['_i']]);
		return array_map(function ($e) {
			unset($e['_i']);
			return $e;
		}, $out);
	}

	/** 75th percentile of the busy buckets */
	private static function p75(array $buckets): int {
		$v = array_values(array_filter($buckets, fn ($x) => $x > 0));
		if ($v === []) {
			return 0;
		}
		sort($v);
		return (int)$v[(int)ceil(0.75 * count($v)) - 1];
	}
}
