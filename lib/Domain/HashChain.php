<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * Tamper evident append only chain for journal / incident records (since 0.4.0).
 *
 * Every record gets hash = HMAC-SHA256(secret, canonical({prev, record, seq})). prev is the hash of the previous
 * link, so editing, deleting, inserting or reordering any row breaks every later hash. Truncating the tail is only
 * detectable against an anchor (last hash + seq + time) that is stored somewhere the attacker cannot rewrite.
 * Pure functions, no I/O. The secret never leaves the server; without it nobody can forge a valid link.
 *
 * Row shape for verify(): {seq:int, prev:?string, hash:?string, record:array}. Rows without a hash are legacy rows
 * (created before the chain existed): counted and skipped. The chain starts at the first hashed row.
 */
final class HashChain {
	public const ANCHOR_PREFIX = 'rwa1';
	private const MAX_DEPTH = 64;

	/**
	 * @param ?string $prevHash hash of the previous link, null for the very first link
	 * @param int $seq sequence number of this link (previous seq + 1, starts at 1)
	 * @return array{hash:string,prev:?string,seq:int}
	 */
	public static function link(?string $prevHash, array $record, string $secret, int $seq = 1): array {
		if ($secret === '') {
			throw new \InvalidArgumentException('empty secret');
		}
		return ['hash' => self::mac($prevHash, $record, $seq, $secret), 'prev' => $prevHash, 'seq' => $seq];
	}

	private static function mac(?string $prev, array $record, int $seq, string $secret): string {
		return hash_hmac('sha256', self::canonicalJson(['prev' => $prev, 'record' => $record, 'seq' => $seq]), $secret);
	}

	/**
	 * @param iterable<array> $rows in chain order (ascending seq)
	 * @return array{ok:bool,checked:int,firstBroken:?array{seq:int,reason:string},legacy:int}
	 */
	public static function verify(iterable $rows, string $secret, ?string $anchor = null): array {
		$a = $anchor === null ? null : self::parseAnchor($anchor);
		if ($anchor !== null && $a === null) {
			return ['ok' => false, 'checked' => 0, 'firstBroken' => ['seq' => 0, 'reason' => 'missing_anchor'], 'legacy' => 0];
		}
		$checked = 0;
		$legacy = 0;
		$lastHash = null;
		$lastSeq = null;
		$anchorSeen = false;
		$firstSeq = null;
		$broken = function (int $seq, string $reason) use (&$checked, &$legacy): array {
			return ['ok' => false, 'checked' => $checked, 'firstBroken' => ['seq' => $seq, 'reason' => $reason], 'legacy' => $legacy];
		};
		foreach ($rows as $row) {
			$hash = $row['hash'] ?? null;
			$seq = (int)($row['seq'] ?? 0);
			if ($hash === null || $hash === '') {
				if ($lastHash !== null) {
					return $broken($seq, 'hash_mismatch'); // a hash was stripped from a chained row
				}
				$legacy++;
				continue;
			}
			$prev = $row['prev'] ?? null;
			if ($lastHash !== null) {
				if ($seq !== $lastSeq + 1) {
					return $broken($seq, 'seq_gap');
				}
				if ($prev !== $lastHash) {
					return $broken($seq, 'prev_mismatch');
				}
			}
			$expected = self::mac($prev === '' ? null : $prev, (array)($row['record'] ?? []), $seq, $secret);
			if (!is_string($hash) || !hash_equals($expected, $hash)) {
				return $broken($seq, 'hash_mismatch');
			}
			$checked++;
			$firstSeq ??= $seq;
			if ($a !== null && $seq === $a['seq']) {
				if (!hash_equals($a['hash'], $hash)) {
					return $broken($seq, 'missing_anchor');
				}
				$anchorSeen = true;
			}
			$lastHash = $hash;
			$lastSeq = $seq;
		}
		if ($a !== null && !$anchorSeen) {
			// tail cut off (chain ends before the anchor) or anchor row replaced; an anchor older than the retained history is not checkable
			if ($lastSeq === null || $lastSeq < $a['seq']) {
				return $broken(($lastSeq ?? 0) + 1, 'missing_anchor');
			}
			if ($firstSeq !== null && $firstSeq <= $a['seq']) {
				return $broken($a['seq'], 'missing_anchor');
			}
		}
		return ['ok' => true, 'checked' => $checked, 'firstBroken' => null, 'legacy' => $legacy];
	}

	/** compact anchor string "rwa1:<seq>:<unix time>:<hash>", safe to store in a config value, mail or webhook */
	public static function anchor(string $lastHash, int $seq, int $time): string {
		return implode(':', [self::ANCHOR_PREFIX, $seq, $time, $lastHash]);
	}

	/** @return ?array{seq:int,time:int,hash:string} null when malformed */
	public static function parseAnchor(string $anchor): ?array {
		if (preg_match('/^' . self::ANCHOR_PREFIX . ':(\d{1,15}):(\d{1,15}):([0-9a-f]{64})\z/', $anchor, $m) !== 1) {
			return null;
		}
		return ['seq' => (int)$m[1], 'time' => (int)$m[2], 'hash' => $m[3]];
	}

	/**
	 * Rewind canonical JSON v1, identical on every PHP version / platform / ini setting:
	 * object keys sorted bytewise, lists kept in order, no whitespace, strings as raw UTF-8 with only " \ and
	 * U+0000..U+001F escaped (\u00xx lowercase), integral floats become integers (with $normalize also integer-like strings, so
	 * a DB driver returning "5" instead of 5 does not change the hash), other
	 * floats the shortest round-trip form "<mantissa>e<exp>", invalid UTF-8 becomes "!b64:<base64>" (lossless).
	 */
	public static function canonicalJson(mixed $v, bool $normalize = true, int $depth = 0): string {
		if ($depth > self::MAX_DEPTH) {
			throw new \InvalidArgumentException('too deep');
		}
		if ($v === null) {
			return 'null';
		}
		if (is_bool($v)) {
			return $v ? 'true' : 'false';
		}
		if (is_int($v)) {
			return (string)$v;
		}
		if (is_float($v)) {
			return self::float($v);
		}
		if (is_string($v)) {
			if ($normalize && preg_match('/^(?:0|-?[1-9][0-9]{0,14})$/', $v) === 1) {
				return $v;
			}
			return self::string($v);
		}
		if (is_array($v)) {
			if ($v === [] || array_is_list($v)) {
				return '[' . implode(',', array_map(fn ($x) => self::canonicalJson($x, $normalize, $depth + 1), $v)) . ']';
			}
			$byKey = [];
			foreach ($v as $k => $x) {
				$byKey[(string)$k] = $x;
			}
			uksort($byKey, 'strcmp');
			$out = [];
			foreach ($byKey as $k => $x) {
				$out[] = self::string((string)$k) . ':' . self::canonicalJson($x, $normalize, $depth + 1);
			}
			return '{' . implode(',', $out) . '}';
		}
		throw new \InvalidArgumentException('unsupported type ' . get_debug_type($v));
	}

	private static function string(string $s): string {
		if (!mb_check_encoding($s, 'UTF-8')) {
			$s = '!b64:' . base64_encode($s);
		}
		$s = strtr($s, ['\\' => '\\\\', '"' => '\\"']);
		$s = (string)preg_replace_callback('/[\x00-\x1f]/', static fn (array $m): string => sprintf('\\u%04x', ord($m[0])), $s);
		return '"' . $s . '"';
	}

	private static function float(float $f): string {
		if (is_nan($f) || is_infinite($f)) {
			throw new \InvalidArgumentException('NaN and INF cannot be hashed');
		}
		if ($f == floor($f) && abs($f) < 1e15) {
			return (string)(int)$f; // also maps -0.0 to 0
		}
		for ($p = 0; $p <= 16; $p++) {
			$s = str_replace(',', '.', sprintf('%.' . $p . 'e', $f));
			if ((float)$s === $f) {
				break;
			}
		}
		if (preg_match('/^(-?)(\d)(?:\.(\d+))?e([+-])(\d+)$/', $s, $m) !== 1) {
			throw new \LogicException('float format');
		}
		$digits = rtrim($m[2] . '.' . ($m[3] ?? ''), '0');
		$digits = rtrim($digits, '.');
		return $m[1] . $digits . 'e' . ($m[4] === '-' ? '-' : '') . (int)$m[5];
	}
}
