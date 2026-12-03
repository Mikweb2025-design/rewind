<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/** Live attack radar: risk of a single event and grouping of events per device. Pure functions. */
final class Radar {
	private const BASE = ['create' => 8, 'copy' => 8, 'write' => 12, 'rename' => 14, 'delete' => 18, 'download' => 6, 'share' => 15, 'share_link' => 35, 'trash_purge' => 55, 'ver_delete' => 55];

	/** 0..100: how worrying one event is on its own (flags of the journal: 1 encrypted, 2 ransom name, 4 note, 8 decoy) */
	public static function risk(string $action, int $flags, ?int $size = null): int {
		$r = self::BASE[$action] ?? 5;
		if (($flags & 8) !== 0) {
			return 100;
		}
		if (($flags & 1) !== 0) {
			$r = max($r, 85);
		}
		if (($flags & (2 | 4)) !== 0) {
			$r = max($r, 80);
		}
		if ($action === 'download' && $size !== null && $size > 268435456) {
			$r = max($r, 30);
		}
		return min(100, $r);
	}

	/** "ransom": red flash on the radar */
	public static function isRansom(int $flags): bool {
		return ($flags & 15) !== 0;
	}

	public static function deviceLabel(string $ua, string $client): string {
		if ($client === AttackDrill::CLIENT) {
			return 'Rewind drill';
		}
		$l = match (true) {
			preg_match('/mirall|nextcloud-desktop/i', $ua) === 1 => 'Nextcloud Desktop',
			preg_match('/android/i', $ua) === 1 => 'Android',
			preg_match('/ios|iphone|ipad/i', $ua) === 1 => 'iPhone / iPad',
			preg_match('/rewind-drill/i', $ua) === 1 => 'Rewind drill',
			preg_match('/mozilla|safari|chrome|firefox/i', $ua) === 1 => 'Browser',
			$ua === '' => $client === 'cli' ? 'occ / cron' : 'Unknown',
			default => mb_substr(explode('/', $ua)[0], 0, 28),
		};
		return $l;
	}

	/** kind of the radar widget: change|encrypted|ransom_name|decoy|download|share|delete */
	public static function kind(string $action, int $flags): string {
		if (($flags & 8) !== 0) {
			return 'decoy';
		}
		if (($flags & 1) !== 0) {
			return 'encrypted';
		}
		if (($flags & (2 | 4)) !== 0) {
			return 'ransom_name';
		}
		return match ($action) {
			'download' => 'download',
			'share', 'share_link' => 'share',
			'delete', 'trash_purge', 'ver_delete' => 'delete',
			default => 'change',
		};
	}

	/**
	 * @param list<array{id:int,uid:string,action:string,path:string,ts:int,client:string,ua:string,flags:int,size:?int,rewind:bool}> $rows newest first (journal)
	 * @param bool $withPaths false for the admin view over every account (file names of other people stay private)
	 * @param array<string,true> $frozen "uid|client" of devices that are frozen ("uid|" = the whole account)
	 * @return array{windowSec:int,devices:list<array>,events:list<array>}
	 */
	public static function build(array $rows, int $now, bool $withPaths, array $frozen = [], int $afterId = 0): array {
		$dev = [];
		$events = [];
		$multi = count(array_unique(array_column($rows, 'uid'))) > 1;
		foreach (array_reverse($rows) as $r) {
			$key = $r['uid'] . '|' . $r['client'];
			$d = &$dev[$key];
			$label = self::deviceLabel($r['ua'], $r['client']);
			$d ??= ['id' => substr(sha1($key), 0, 10), 'uid' => $r['uid'], 'client' => $r['client'], 'label' => ($multi ? $r['uid'] . ' · ' : '') . $label, 'frozen' => isset($frozen[$key]) || isset($frozen[$r['uid'] . '|']), 'lastSeen' => 0, 'risk' => 0];
			$risk = self::risk($r['action'], $r['flags'], $r['size']);
			$d['lastSeen'] = max($d['lastSeen'], $r['ts']);
			$d['risk'] = max($d['risk'], $risk);
			if ($r['id'] > $afterId) {
				$events[] = ['id' => $r['id'], 'ts' => $r['ts'], 'deviceId' => $d['id'], 'risk' => $risk, 'bytes' => (int)($r['size'] ?? 0), 'kind' => self::kind($r['action'], $r['flags']), 'action' => $r['action'],
					'name' => $withPaths ? basename($r['path']) : '', 'path' => $withPaths ? $r['path'] : '', 'uid' => $r['uid'], 'rewind' => $r['rewind']];
			}
			unset($d);
		}
		$list = array_values($dev);
		usort($list, fn ($a, $b) => $b['lastSeen'] <=> $a['lastSeen']);
		return ['windowSec' => 3600, 'devices' => $list, 'events' => $events];
	}
}
