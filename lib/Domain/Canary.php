<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * Decoy files (tripwires). Rewind places them in the root of every watched account and in a few top-level folders.
 * Nobody has a reason to change them; ransomware encrypts everything it finds, so touching one is a near-certain sign of an attack.
 *
 * The names are visible on purpose: the desktop client does not sync hidden files (".name") by default, so a hidden decoy would never
 * reach an infected computer. "!" sorts them first, where ransomware that walks a folder in order starts.
 */
final class Canary {
	public const PREFIX = '!Rewind-canary';
	public const NAMES = ['!Rewind-canary (do not edit).docx', '!Rewind-canary (do not edit).pdf'];

	public static function isCanary(string $basename): bool {
		return in_array($basename, self::NAMES, true);
	}

	public static function isCanaryPath(string $path): bool {
		return self::isCanary(basename($path));
	}

	/** an encrypted or renamed copy of a decoy: "!Rewind-canary (do not edit).pdf.locked", "!Rewind-canary (do not edit).[id].lockbit" */
	public static function isDerivative(string $basename): bool {
		return str_starts_with($basename, self::PREFIX) && !self::isCanary($basename);
	}

	/** the web interface of the owner (deliberate action), as opposed to a sync client, WebDAV mount or script */
	public static function isBrowser(string $ua): bool {
		if (preg_match('/mirall|nextcloud-(android|ios|desktop)|ownCloud|csyncoC|davfs|WebDAVFS|Microsoft-WebDAV|gvfs|rclone|cyberduck|curl|python|java\/|okhttp|go-http/i', $ua) === 1) {
			return false;
		}
		return preg_match('#Mozilla/5\.0 .*(Gecko|AppleWebKit)#', $ua) === 1;
	}

	/**
	 * Was a decoy touched by this file event?
	 * 'hard' = a device changed, renamed, deleted or encrypted a decoy (attack: score 100, freeze in freeze modes)
	 * 'soft' = the owner did it in the web interface (warning only, the decoy is recreated)
	 * null   = not a decoy, or a harmless event (a read, a create of the exact name, a copy)
	 */
	public static function classify(string $action, string $path, ?string $oldPath, string $ua): ?string {
		$name = basename($path);
		$touched = match ($action) {
			'delete' => self::isCanary($name),
			'write' => self::isCanary($name) || self::isDerivative($name),
			'rename' => ($oldPath !== null && self::isCanary(basename($oldPath))) || self::isDerivative($name),
			'create', 'copy' => self::isDerivative($name),
			default => false,
		};
		if (!$touched) {
			return null;
		}
		return self::isBrowser($ua) ? 'soft' : 'hard';
	}

	/**
	 * Keep decoys out of a rewind plan: their restore/trash steps are noise (Rewind places missing decoys again itself);
	 * a decoy renamed by ransomware is not renamed back when a fresh decoy already sits at the old name: the renamed copy goes to the trash.
	 * Rollbacks of an overwritten decoy stay (they bring the original content back).
	 *
	 * @param list<array<string,mixed>> $steps planner steps
	 * @param callable(string):bool $exists does a path exist now
	 * @return list<array<string,mixed>>
	 */
	public static function adjustPlan(array $steps, callable $exists): array {
		$out = [];
		foreach ($steps as $s) {
			switch ($s['type']) {
				case 'restore':
				case 'trash':
					if (self::isCanaryPath((string)$s['path'])) {
						continue 2;
					}
					break;
				case 'rename':
					if (self::isCanaryPath((string)$s['to']) && $exists((string)$s['to'])) {
						$s = ['type' => 'trash', 'path' => $s['from'], 'file_id' => $s['file_id'] ?? null, 'ts' => $s['ts'] ?? 0];
					}
					break;
			}
			$out[] = $s;
		}
		return $out;
	}

	/**
	 * The places of the decoys of one account: the root and the configured top-level folders that exist.
	 * @param list<string> $folders configured top-level folder names
	 * @param callable(string):bool $isFolder
	 * @return list<string> paths relative to the account root ("/", "/Documents")
	 */
	public static function locations(array $folders, callable $isFolder): array {
		$out = ['/'];
		foreach ($folders as $f) {
			$f = trim(str_replace(['\\', '..'], '', (string)$f), '/');
			if ($f === '' || str_contains($f, '/')) {
				continue;
			}
			if ($isFolder($f) && !in_array('/' . $f, $out, true)) {
				$out[] = '/' . $f;
			}
		}
		return $out;
	}
}
