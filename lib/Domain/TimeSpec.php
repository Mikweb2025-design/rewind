<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/** Moments and paths as typed on the command line (occ rewind:restore). */
final class TimeSpec {
	private const UNITS = ['s' => 1, 'sec' => 1, 'second' => 1, 'm' => 60, 'min' => 60, 'minute' => 60, 'h' => 3600, 'hour' => 3600, 'd' => 86400, 'day' => 86400, 'w' => 604800, 'week' => 604800];

	/**
	 * "@1764400000", "1764400000", "2h", "-90m", "3 days ago", "2026-11-29 10:00", "2026-11-29T10:00:00+01:00", "yesterday 18:00"
	 * @throws \InvalidArgumentException when the moment cannot be read or lies in the future
	 */
	public static function parse(string $spec, int $now, ?\DateTimeZone $tz = null): int {
		$s = trim($spec);
		if ($s === '') {
			throw new \InvalidArgumentException('empty moment');
		}
		if (preg_match('/^@?(\d{9,11})$/', $s, $m) === 1) {
			$ts = (int)$m[1];
		} elseif (preg_match('/^-?(\d+)\s*(s|sec|m|min|h|d|w)$/i', $s, $m) === 1
			|| preg_match('/^(\d+)\s*(second|minute|hour|day|week)s?(?:\s+ago)?$/i', $s, $m) === 1) {
			$ts = $now - (int)$m[1] * self::UNITS[strtolower($m[2])];
		} else {
			$ts = self::absolute($s, $now, $tz ?? new \DateTimeZone(date_default_timezone_get()));
		}
		if ($ts > $now) {
			throw new \InvalidArgumentException('moment lies in the future: ' . gmdate('Y-m-d H:i:s', $ts) . ' UTC');
		}
		if ($ts <= 0) {
			throw new \InvalidArgumentException('invalid moment: ' . $spec);
		}
		return $ts;
	}

	private static function absolute(string $s, int $now, \DateTimeZone $tz): int {
		try {
			$info = date_parse($s);
			if (!empty($info['zone_type']) && ($info['error_count'] ?? 1) === 0) {
				// an explicit offset or zone ("...T08:00:00+01:00", "... UTC"): modify() would ignore it
				$r = new \DateTimeImmutable($s, $tz);
			} else {
				$d = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
				$r = @$d->modify($s);
			}
		} catch (\Throwable) {
			$r = false;
		}
		if ($r === false) {
			throw new \InvalidArgumentException('cannot read the moment "' . $s . '" (examples: "2h", "3 days ago", "2026-11-29 10:00", "@1764400000")');
		}
		return $r->getTimestamp();
	}

	/** a path inside an account as typed: "Docs/a.txt", "/Docs/", "\Docs" -> "/Docs/a.txt", "/Docs"; ".." is never allowed */
	public static function path(string $p): string {
		$p = str_replace('\\', '/', trim($p));
		$parts = [];
		foreach (explode('/', $p) as $seg) {
			if ($seg === '' || $seg === '.') {
				continue;
			}
			if ($seg === '..') {
				throw new \InvalidArgumentException('".." is not allowed in a path');
			}
			$parts[] = $seg;
		}
		return '/' . implode('/', $parts);
	}
}
