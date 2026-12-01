<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * What a file looked like at one moment, for the "then vs now" comparison: kind of content (text, image, other)
 * and a fingerprint (entropy, magic bytes, looks encrypted). Pure functions on the first bytes.
 */
final class Snapshot {
	/** text up to this size is diffed line by line */
	public const TEXT_MAX = 262144;
	/** images up to this size are shown inline */
	public const IMAGE_MAX = 4194304;
	public const IMAGE_EXT = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp'];
	private const TEXT_EXT = ['txt', 'md', 'csv', 'tsv', 'json', 'xml', 'html', 'htm', 'php', 'js', 'ts', 'css', 'scss', 'py', 'rb', 'go', 'rs', 'java', 'kt', 'c', 'cpp', 'h', 'hpp', 'cs', 'sh',
		'sql', 'log', 'ini', 'conf', 'cfg', 'toml', 'yml', 'yaml', 'rtf', 'ics', 'vcf', 'tex', 'org', 'rst', 'env', 'properties', 'svg'];

	public static function ext(string $path): string {
		$b = basename($path);
		$p = strrpos($b, '.');
		return $p === false ? '' : strtolower(substr($b, $p + 1));
	}

	/** text | image | binary */
	public static function kind(string $path, string $mime, string $head): string {
		$ext = self::ext($path);
		if (isset(self::IMAGE_EXT[$ext]) && Entropy::magicOk($ext === 'webp' || $ext === 'bmp' ? 'png' : $ext, $head) !== false) {
			if ($ext === 'webp' ? str_starts_with($head, 'RIFF') : ($ext === 'bmp' ? str_starts_with($head, 'BM') : true)) {
				return 'image';
			}
		}
		$textual = in_array($ext, self::TEXT_EXT, true) || str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'application/javascript'], true);
		if ($textual && self::isText($head)) {
			return 'text';
		}
		return 'binary';
	}

	/** no NUL bytes and valid UTF-8 (a cut multibyte character at the end of the sample is fine) */
	public static function isText(string $s): bool {
		if ($s === '') {
			return true;
		}
		if (str_contains($s, "\0")) {
			return false;
		}
		if (mb_check_encoding($s, 'UTF-8')) {
			return true;
		}
		for ($cut = 1; $cut <= 3; $cut++) {
			if (mb_check_encoding(substr($s, 0, -$cut), 'UTF-8')) {
				return true;
			}
		}
		return false;
	}

	/** @return array{entropy:float,magic:?bool,encrypted:bool} */
	public static function fingerprint(string $path, string $head): array {
		$ext = self::ext($path);
		// ransomware appends its own extension: judge "photo.jpg.locked" as a jpg
		$base = basename($path);
		if (Signals::ransomExtension($ext) && substr_count($base, '.') >= 2) {
			$ext = self::ext(substr($base, 0, (int)strrpos($base, '.')));
		}
		$sample = substr($head, 0, 4096);
		return ['entropy' => round(Entropy::shannon($sample), 2), 'magic' => Entropy::magicOk($ext, $head),
			'encrypted' => Entropy::looksEncrypted($ext, $head) || (strlen($head) >= 1024 && Entropy::magicOk($ext, $head) === false && Entropy::shannon($sample) > 7.5)];
	}

	/** a short verdict for the two sides: same | changed | encrypted (now looks encrypted, then did not) | recovered | added | removed */
	public static function verdict(?array $then, ?array $now): string {
		if ($then === null && $now === null) {
			return 'same';
		}
		if ($then === null) {
			return 'added';
		}
		if ($now === null) {
			return 'removed';
		}
		if (($then['hash'] ?? null) !== null && ($then['hash'] ?? null) === ($now['hash'] ?? null)) {
			return 'same';
		}
		if ($now['encrypted'] && !$then['encrypted']) {
			return 'encrypted';
		}
		if ($then['encrypted'] && !$now['encrypted']) {
			return 'recovered';
		}
		return 'changed';
	}
}
