<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * Line diff for the "then vs now" comparison: longest common subsequence after trimming the common head and tail,
 * grouped into hunks with context lines. Pure, no Nextcloud.
 */
final class LineDiff {
	/** above this many cells (lines then x lines now, after trimming) the middle is shown as replaced instead of diffed */
	public const MAX_CELLS = 4000000;

	/** @return list<string> */
	public static function lines(string $text): array {
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		if ($text === '') {
			return [];
		}
		$l = explode("\n", $text);
		if (end($l) === '') {
			array_pop($l);
		}
		return $l;
	}

	/**
	 * @param list<string> $a then
	 * @param list<string> $b now
	 * @return list<array{0:string,1:string}> ops: ['=', line] | ['-', line] (only then) | ['+', line] (only now)
	 */
	public static function diff(array $a, array $b): array {
		$n = count($a);
		$m = count($b);
		$pre = 0;
		while ($pre < $n && $pre < $m && $a[$pre] === $b[$pre]) {
			$pre++;
		}
		$suf = 0;
		while ($suf < $n - $pre && $suf < $m - $pre && $a[$n - 1 - $suf] === $b[$m - 1 - $suf]) {
			$suf++;
		}
		$ops = [];
		for ($i = 0; $i < $pre; $i++) {
			$ops[] = ['=', $a[$i]];
		}
		$ma = array_slice($a, $pre, $n - $pre - $suf);
		$mb = array_slice($b, $pre, $m - $pre - $suf);
		foreach (self::middle($ma, $mb) as $o) {
			$ops[] = $o;
		}
		for ($i = $n - $suf; $i < $n; $i++) {
			$ops[] = ['=', $a[$i]];
		}
		return $ops;
	}

	/** @return list<array{0:string,1:string}> */
	private static function middle(array $a, array $b): array {
		$n = count($a);
		$m = count($b);
		if ($n === 0 || $m === 0 || $n * $m > self::MAX_CELLS) {
			return array_merge(array_map(fn ($l) => ['-', $l], $a), array_map(fn ($l) => ['+', $l], $b));
		}
		// LCS lengths from the end, one row at a time kept for the walk (n+1 rows of m+1 ints)
		$L = array_fill(0, $n + 1, null);
		$L[$n] = array_fill(0, $m + 1, 0);
		for ($i = $n - 1; $i >= 0; $i--) {
			$row = array_fill(0, $m + 1, 0);
			$next = $L[$i + 1];
			$ai = $a[$i];
			for ($j = $m - 1; $j >= 0; $j--) {
				$row[$j] = $ai === $b[$j] ? $next[$j + 1] + 1 : max($next[$j], $row[$j + 1]);
			}
			$L[$i] = $row;
		}
		$ops = [];
		$i = 0;
		$j = 0;
		while ($i < $n && $j < $m) {
			if ($a[$i] === $b[$j]) {
				$ops[] = ['=', $a[$i]];
				$i++;
				$j++;
			} elseif ($L[$i + 1][$j] >= $L[$i][$j + 1]) {
				$ops[] = ['-', $a[$i++]];
			} else {
				$ops[] = ['+', $b[$j++]];
			}
		}
		while ($i < $n) {
			$ops[] = ['-', $a[$i++]];
		}
		while ($j < $m) {
			$ops[] = ['+', $b[$j++]];
		}
		return $ops;
	}

	/**
	 * Group ops into hunks with $context unchanged lines around each change.
	 * @return array{hunks:list<array{rows:list<array{t:string,a:?int,b:?int,text:string}>}>,added:int,removed:int,same:int}
	 */
	public static function hunks(array $ops, int $context = 3, int $maxRows = 600, int $maxLen = 400): array {
		$rows = [];
		$a = 0;
		$b = 0;
		$added = $removed = $same = 0;
		foreach ($ops as [$t, $text]) {
			$text = mb_strlen($text) > $maxLen ? mb_substr($text, 0, $maxLen) . '…' : $text;
			if ($t === '=') {
				$a++;
				$b++;
				$same++;
				$rows[] = ['t' => '=', 'a' => $a, 'b' => $b, 'text' => $text];
			} elseif ($t === '-') {
				$a++;
				$removed++;
				$rows[] = ['t' => '-', 'a' => $a, 'b' => null, 'text' => $text];
			} else {
				$b++;
				$added++;
				$rows[] = ['t' => '+', 'a' => null, 'b' => $b, 'text' => $text];
			}
		}
		$keep = [];
		foreach ($rows as $k => $r) {
			if ($r['t'] !== '=') {
				for ($x = max(0, $k - $context); $x <= min(count($rows) - 1, $k + $context); $x++) {
					$keep[$x] = true;
				}
			}
		}
		$hunks = [];
		$cur = null;
		$last = -2;
		$total = 0;
		ksort($keep);
		foreach (array_keys($keep) as $k) {
			if ($total >= $maxRows) {
				break;
			}
			if ($k !== $last + 1 || $cur === null) {
				if ($cur !== null) {
					$hunks[] = $cur;
				}
				$cur = ['rows' => []];
			}
			$cur['rows'][] = $rows[$k];
			$total++;
			$last = $k;
		}
		if ($cur !== null) {
			$hunks[] = $cur;
		}
		return ['hunks' => $hunks, 'added' => $added, 'removed' => $removed, 'same' => $same, 'truncated' => $total >= $maxRows];
	}
}
