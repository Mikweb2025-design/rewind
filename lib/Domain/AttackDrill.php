<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/** Attack drill ("Test my shield"): sample files, the fake attack and the verdict. Pure and deterministic. */
final class AttackDrill {
	public const FOLDER = 'Rewind-Drill';
	public const CLIENT = 'rwdrill';
	public const UA = 'Rewind-Drill/0.4';
	public const FILES = 12;
	/** files attacked per request (the freeze only blocks the next request: the wrapper is built when the request starts) */
	public const CHUNK = 3;

	/** @return list<array{name:string,content:string}> readable text, plus binary files with the right magic bytes; every file is at least 2 KB (smaller files are not judged by content) */
	public static function sampleFiles(int $n = self::FILES, string $seed = 'rewind'): array {
		$out = [];
		for ($i = 0; $i < $n; $i++) {
			$kind = $i % 4;
			$body = self::stream($seed . ':plain:' . $i, 2600 + 37 * $i);
			if ($kind === 0) {
				$words = ['report', 'invoice', 'meeting', 'budget', 'holiday', 'contract', 'photo', 'family', 'project', 'notes'];
				$t = '';
				for ($k = 0; strlen($t) < 2600; $k++) {
					$t .= $words[(ord($body[$k % strlen($body)]) + $i) % 10] . ($k % 9 === 8 ? ".\n" : ' ');
				}
				$out[] = ['name' => "letter-$i.txt", 'content' => $t];
			} elseif ($kind === 1) {
				$out[] = ['name' => "photo-$i.jpg", 'content' => "\xff\xd8\xff\xe0" . $body];
			} elseif ($kind === 2) {
				$out[] = ['name' => "invoice-$i.pdf", 'content' => "%PDF-1.7\n" . $body];
			} else {
				$out[] = ['name' => "sheet-$i.docx", 'content' => "PK\x03\x04" . $body];
			}
		}
		return $out;
	}

	/** deterministic pseudo random bytes (HMAC stream): high entropy like real ciphertext */
	public static function stream(string $key, int $len): string {
		$o = '';
		for ($c = 0; strlen($o) < $len; $c++) {
			$o .= hash_hmac('sha256', (string)$c, $key, true);
		}
		return substr($o, 0, $len);
	}

	public static function encrypt(string $plain, string $key): string {
		return self::stream($key, max(2048, strlen($plain)));
	}

	public static function lockedName(string $name): string {
		return $name . '.locked';
	}

	public const NOTE_NAME = 'README_DECRYPT.txt';
	public const NOTE_TEXT = "This is a Rewind attack drill. No real files were harmed.\nYOUR FILES ARE ENCRYPTED (simulation). HOW TO RECOVER FILES: nothing to do, Rewind restores them.\n";

	/** the order of the fake attack: [file index, style] style "inplace" = overwrite then rename, "copy" = write the .locked copy then delete the original; a ransom note after the 4th file */
	public static function plan(int $n = self::FILES): array {
		$steps = [];
		for ($i = 0; $i < $n; $i++) {
			$steps[] = ['i' => $i, 'style' => $i % 2 === 0 ? 'inplace' : 'copy', 'note' => $i === 3];
		}
		return $steps;
	}

	/**
	 * @param array{mode:string,detectMs:?int,freezeMs:?int,blocked:?bool,encrypted:int,total:int,restored:int,restoreTotal:int,exact:bool,extra:int} $m measurements
	 * @return array{level:string,headline:array{detect:?string,freeze:?string,restored:?string},facts:list<string>,advice:list<string>}
	 */
	public static function verdict(array $m): array {
		$facts = [];
		$advice = [];
		$detected = $m['detectMs'] !== null;
		$frozen = $m['freezeMs'] !== null;
		if (!$detected) {
			$facts[] = 'not_detected';
			$advice[] = 'check_shield_on';
		} elseif (!$frozen) {
			$facts[] = 'detected_not_frozen';
			$advice[] = 'switch_to_freeze';
		} elseif ($m['blocked'] === true) {
			$facts[] = 'freeze_blocks_writes';
		} else {
			$facts[] = 'freeze_leaks';
			$advice[] = 'freeze_not_blocking';
		}
		$restoredAll = $m['restoreTotal'] > 0 && $m['restored'] === $m['restoreTotal'] && $m['exact'];
		$facts[] = $restoredAll ? 'restored_exact' : 'restore_incomplete';
		if (!$restoredAll) {
			$advice[] = 'check_coverage';
		}
		if ($m['extra'] > 0) {
			$facts[] = 'extra_files';
		}
		$level = 'good';
		if (!$detected || !$restoredAll || ($frozen && $m['blocked'] !== true)) {
			$level = 'bad';
		} elseif (!$frozen || $m['encrypted'] > intdiv($m['total'], 2)) {
			$level = 'warn';
		}
		$sec = fn (?int $ms): ?string => $ms === null ? null : number_format($ms / 1000, 1, '.', '');
		return ['level' => $level, 'headline' => ['detect' => $sec($m['detectMs']), 'freeze' => $sec($m['freezeMs']), 'restored' => $restoredAll || $m['restoreTotal'] > 0 ? $m['restored'] . '/' . $m['restoreTotal'] : null], 'facts' => $facts, 'advice' => $advice];
	}

	/** every path the drill may touch must be inside its sandbox folder */
	public static function insideSandbox(string $path): bool {
		$p = '/' . trim(str_replace('\\', '/', $path), '/');
		return preg_match('#(^|/)\.\.(/|$)#', $p) !== 1 && (str_starts_with($p . '/', '/' . self::FOLDER . '/') && $p !== '/' . self::FOLDER);
	}
}
