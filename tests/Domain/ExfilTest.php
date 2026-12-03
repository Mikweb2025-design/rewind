<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\Detector;
use OCA\Rewind\Domain\Exfil;
use OCA\Rewind\Tests\TestCase;

final class ExfilTest extends TestCase {
	private const T0 = 1800000000;
	private const MB = 1048576;

	private function dl(int $n, int $start, int $step, int $bytes, array $extra = [], string $dir = '/Docs'): array {
		$e = [];
		for ($i = 0; $i < $n; $i++) {
			$e[] = ['ts' => $start + $i * $step, 'type' => 'download', 'path' => "$dir/f$i.pdf", 'bytes' => $bytes] + $extra;
		}
		return $e;
	}

	private function kinds(array $signals): array {
		return array_column($signals, 'kind');
	}

	private function sig(array $signals, string $kind): ?array {
		foreach ($signals as $s) {
			if ($s['kind'] === $kind) {
				return $s;
			}
		}
		return null;
	}

	public function testNormalUseIsQuiet(): void {
		$ev = $this->dl(30, self::T0, 60, 2 * self::MB);
		$ev[] = ['ts' => self::T0 + 10, 'type' => 'share_create', 'path' => '/a', 'external' => true];
		$ev[] = ['ts' => self::T0 + 20, 'type' => 'share_public_create', 'path' => '/b', 'hasPassword' => true, 'hasExpiry' => true];
		$ev[] = ['ts' => self::T0 + 30, 'type' => 'trash_empty', 'path' => '', 'count' => 12];
		$this->assertSame([], Exfil::analyze($ev));
	}

	public function testBigFirstSyncIsIgnored(): void {
		$ev = $this->dl(5000, self::T0, 1, 4 * self::MB, ['isSync' => true]);
		$this->assertSame([], Exfil::analyze($ev));
	}

	public function testSmallRangedReadsAreIgnored(): void {
		$ev = $this->dl(3000, self::T0, 1, 64 * 1024, ['ranged' => true]);
		$this->assertSame([], Exfil::analyze($ev));
		// but big ranged reads are real transfers
		$ev = $this->dl(300, self::T0, 1, 10 * self::MB, ['ranged' => true]);
		$this->assertContains(Exfil::MASS_DOWNLOAD, $this->kinds(Exfil::analyze($ev)));
	}

	public function testNightlyBackupClient(): void {
		// flagged as sync: nothing
		$night = $this->dl(4000, self::T0, 2, 3 * self::MB, ['isSync' => true]);
		$this->assertSame([], Exfil::analyze($night));
		// not flagged, but learnt in the baseline from previous nights: nothing
		$history = [];
		for ($d = 1; $d <= 10; $d++) {
			$history = array_merge($history, $this->dl(4000, self::T0 - $d * 86400, 2, 3 * self::MB));
		}
		$b = Exfil::baseline($history);
		$this->assertTrue($b['typicalDownloadsPerHour'] >= 1800);
		$this->assertSame([], Exfil::analyze($this->dl(4000, self::T0, 2, 3 * self::MB), $b));
		// without a baseline the same unflagged stream is flagged
		$this->assertContains(Exfil::MASS_DOWNLOAD, $this->kinds(Exfil::analyze($this->dl(4000, self::T0, 2, 3 * self::MB))));
	}

	public function testFolderZipOf200SmallFiles(): void {
		$ev = [['ts' => self::T0, 'type' => 'download', 'path' => '/Photos', 'bytes' => 30 * self::MB, 'count' => 200]];
		$this->assertSame([], Exfil::analyze($ev));
	}

	public function testHugeZipStillCounts(): void {
		$ev = [['ts' => self::T0, 'type' => 'download', 'path' => '/', 'bytes' => 20 * 1073741824, 'count' => 40000]];
		$s = $this->sig(Exfil::analyze($ev), Exfil::MASS_DOWNLOAD);
		$this->assertTrue($s !== null);
		$this->assertTrue($s['score'] >= 70);
		$this->assertSame('freeze', $s['suggestedAction']);
	}

	public function testMassDownloadAttack(): void {
		$b = ['typicalDownloadsPerHour' => 20, 'typicalBytesPerHour' => 100 * self::MB, 'typicalSharesPerDay' => 1];
		$ev = $this->dl(800, self::T0, 1, 2 * self::MB);
		$s = $this->sig(Exfil::analyze($ev, $b), Exfil::MASS_DOWNLOAD);
		$this->assertTrue($s !== null);
		$this->assertTrue($s['score'] >= 70, 'score ' . $s['score']);
		$this->assertSame('freeze', $s['suggestedAction']);
		$this->assertSame(self::T0, $s['window']['from']);
		$this->assertTrue($s['window']['to'] <= self::T0 + 799);
		$this->assertSame(5, count($s['evidence'][1]['samplePaths']));
	}

	public function testSlowAttackWithinWindowOnly(): void {
		// 150 files, one every 20 min: never 100 in 15 minutes
		$this->assertSame([], Exfil::analyze($this->dl(150, self::T0, 1200, 5 * self::MB)));
	}

	public function testDownloadThresholdEdges(): void {
		$o = ['download_min_files' => 100];
		$this->assertSame([], Exfil::analyze($this->dl(99, self::T0, 1, self::MB), [], $o));
		$s = $this->sig(Exfil::analyze($this->dl(100, self::T0, 1, self::MB), [], $o), Exfil::MASS_DOWNLOAD);
		$this->assertTrue($s !== null);
		$this->assertSame(40, $s['score']);
		$this->assertSame('warn', $s['suggestedAction']);
		// files at threshold but nearly no bytes: no theft
		$this->assertSame([], Exfil::analyze($this->dl(100, self::T0, 1, 1000), [], $o));
		// custom options
		$this->assertContains(Exfil::MASS_DOWNLOAD, $this->kinds(Exfil::analyze($this->dl(20, self::T0, 1, self::MB), [], ['download_min_files' => 20, 'download_min_bytes' => 10 * self::MB])));
		// window edge: 100 files exactly 900 s apart in total still inside, 901 outside
		$in = $this->dl(100, self::T0, 9, self::MB);
		$in[99]['ts'] = self::T0 + 900;
		$this->assertContains(Exfil::MASS_DOWNLOAD, $this->kinds(Exfil::analyze($in, [], $o)));
		$in[99]['ts'] = self::T0 + 901;
		$this->assertSame([], Exfil::analyze($in, [], $o));
	}

	public function testRepeatedDownloadOfSameFileIsOneFile(): void {
		$ev = [];
		for ($i = 0; $i < 500; $i++) {
			$ev[] = ['ts' => self::T0 + $i, 'type' => 'download', 'path' => '/video.mp4', 'bytes' => self::MB];
		}
		$this->assertSame([], Exfil::analyze($ev));
	}

	public function testBulkPublicLinks(): void {
		$ev = [];
		for ($i = 0; $i < 10; $i++) {
			$ev[] = ['ts' => self::T0 + $i * 20, 'type' => 'share_public_create', 'path' => "/p$i"];
		}
		$s = $this->sig(Exfil::analyze($ev), Exfil::BULK_PUBLIC_LINKS);
		$this->assertTrue($s !== null);
		$this->assertSame('revoke_links', $s['suggestedAction']);
		$this->assertSame(10, $s['evidence'][0]['links']);
		// protected links: 10 are fine, it takes more
		$prot = array_map(fn ($e) => $e + ['hasPassword' => true, 'hasExpiry' => true], $ev);
		$this->assertSame([], Exfil::analyze(array_slice($prot, 0, 9)));
		$this->assertContains(Exfil::BULK_PUBLIC_LINKS, $this->kinds(Exfil::analyze($prot)));
		// weights: 7 unprotected = 14 >= 10 ; 4 unprotected = 8 < 10
		$this->assertContains(Exfil::BULK_PUBLIC_LINKS, $this->kinds(Exfil::analyze(array_slice($ev, 0, 5))));
		$this->assertSame([], Exfil::analyze(array_slice($ev, 0, 4)));
		// spread out over 2 hours: nothing
		$slow = [];
		for ($i = 0; $i < 20; $i++) {
			$slow[] = ['ts' => self::T0 + $i * 400, 'type' => 'share_public_create', 'path' => "/p$i", 'hasPassword' => true];
		}
		$this->assertSame([], Exfil::analyze($slow));
	}

	public function testBaselineRaisesLinkThreshold(): void {
		$ev = [];
		for ($i = 0; $i < 20; $i++) {
			$ev[] = ['ts' => self::T0 + $i * 10, 'type' => 'share_public_create', 'path' => "/p$i", 'hasPassword' => true, 'hasExpiry' => true];
		}
		$this->assertContains(Exfil::BULK_PUBLIC_LINKS, $this->kinds(Exfil::analyze($ev)));
		$this->assertSame([], Exfil::analyze($ev, ['typicalSharesPerDay' => 30]));
	}

	public function testMassExternalShare(): void {
		$ev = [];
		for ($i = 0; $i < 10; $i++) {
			$ev[] = ['ts' => self::T0 + $i * 30, 'type' => 'share_create', 'path' => "/c$i", 'external' => true];
		}
		$s = $this->sig(Exfil::analyze($ev), Exfil::MASS_EXTERNAL_SHARE);
		$this->assertTrue($s !== null);
		$this->assertSame('warn', $s['suggestedAction']);
		$this->assertSame([], Exfil::analyze(array_slice($ev, 0, 9)));
		// internal shares do not count
		$internal = array_map(fn ($e) => ['external' => false] + $e, $ev);
		$this->assertSame([], Exfil::analyze($internal));
	}

	public function testTrashEmptyingEdges(): void {
		$one = fn (int $n) => [['ts' => self::T0, 'type' => 'trash_empty', 'path' => '', 'count' => $n]];
		$this->assertSame([], Exfil::analyze($one(199)));
		$s = $this->sig(Exfil::analyze($one(200)), Exfil::TRASH_PURGE);
		$this->assertTrue($s !== null);
		$this->assertSame(55, $s['score']);
		$this->assertSame('warn', $s['suggestedAction']);
		$big = $this->sig(Exfil::analyze($one(5000)), Exfil::TRASH_PURGE);
		$this->assertTrue($big['score'] >= 70);
		$this->assertSame('freeze', $big['suggestedAction']);
	}

	public function testCleanupDayIsNotDestruction(): void {
		// user deletes 300 files and empties the trash once: purge warning at most, no destruction
		$ev = [
			['ts' => self::T0, 'type' => 'file_delete', 'path' => '/old', 'count' => 300],
			['ts' => self::T0 + 60, 'type' => 'trash_empty', 'path' => '', 'count' => 300],
		];
		$k = $this->kinds(Exfil::analyze($ev));
		$this->assertContains(Exfil::TRASH_PURGE, $k);
		$this->assertNotContains(Exfil::RECOVERY_DESTRUCTION, $k);
	}

	public function testRecoveryDestruction(): void {
		$ev = [
			['ts' => self::T0, 'type' => 'version_delete', 'path' => '/', 'count' => 3000],
			['ts' => self::T0 + 120, 'type' => 'trash_empty', 'path' => '', 'count' => 800],
		];
		$s = Exfil::analyze($ev);
		$d = $this->sig($s, Exfil::RECOVERY_DESTRUCTION);
		$this->assertTrue($d !== null);
		$this->assertTrue($d['score'] >= 85);
		$this->assertSame('freeze', $d['suggestedAction']);
		$this->assertSame(self::T0, $d['window']['from']);
		$this->assertSame($d['score'], $s[0]['score']); // sorted, highest first
		// version purge alone at 1.2x is not destruction
		$this->assertNotContains(Exfil::RECOVERY_DESTRUCTION, $this->kinds(Exfil::analyze([['count' => 600] + $ev[0]])));
		// hard purge (>= 3x) together with mass delete is
		$ev2 = [
			['ts' => self::T0, 'type' => 'file_delete', 'path' => '/x', 'count' => 4000],
			['ts' => self::T0 + 30, 'type' => 'version_delete', 'path' => '/', 'count' => 2000],
		];
		$this->assertContains(Exfil::RECOVERY_DESTRUCTION, $this->kinds(Exfil::analyze($ev2)));
		// purges spread over more than the window are not combined
		$ev[1]['ts'] = self::T0 + 7200;
		$this->assertNotContains(Exfil::RECOVERY_DESTRUCTION, $this->kinds(Exfil::analyze($ev)));
	}

	public function testEscalate(): void {
		$none = Exfil::escalate(55, []);
		$this->assertSame(['score' => 55, 'escalated' => false, 'reasons' => []], $none);
		$destroy = Exfil::analyze([
			['ts' => self::T0, 'type' => 'version_delete', 'path' => '/', 'count' => 3000],
			['ts' => self::T0 + 1, 'type' => 'trash_empty', 'path' => '', 'count' => 800],
		]);
		$e = Exfil::escalate(45, $destroy);
		$this->assertTrue($e['escalated']);
		$this->assertTrue($e['score'] >= 90);
		$this->assertSame(['recovery_destruction'], $e['reasons']);
		// weak ransomware hint becomes at least a freeze
		$w = Exfil::escalate(25, $destroy);
		$this->assertTrue($w['score'] >= Detector::FREEZE);
		// no ransomware hint at all: destruction alone does not invent one
		$this->assertSame(10, Exfil::escalate(10, $destroy)['score']);
		// a single purge adds a little
		$purge = Exfil::analyze([['ts' => self::T0, 'type' => 'trash_empty', 'path' => '', 'count' => 400]]);
		$this->assertSame(60, Exfil::escalate(50, $purge)['score']);
		$this->assertSame(100, Exfil::escalate(98, $destroy)['score']);
	}

	public function testBaseline(): void {
		$this->assertSame(['typicalDownloadsPerHour' => 0, 'typicalBytesPerHour' => 0, 'typicalSharesPerDay' => 0], Exfil::baseline([]));
		$h = [];
		foreach ([10, 20, 30, 40] as $i => $n) {
			$h = array_merge($h, $this->dl($n, self::T0 + $i * 3600, 1, self::MB, [], "/d$i"));
		}
		$h = array_merge($h, $this->dl(500, self::T0 + 9 * 3600, 1, self::MB, ['isSync' => true]));
		$h[] = ['ts' => self::T0, 'type' => 'share_public_create', 'path' => '/s'];
		$h[] = ['ts' => self::T0 + 5, 'type' => 'share_create', 'path' => '/s2'];
		$b = Exfil::baseline($h);
		$this->assertSame(30, $b['typicalDownloadsPerHour']);
		$this->assertSame(30 * self::MB, $b['typicalBytesPerHour']);
		$this->assertTrue($b['typicalSharesPerDay'] >= 2);
	}

	public function testDeterministicAndOrderIndependent(): void {
		$ev = $this->dl(300, self::T0, 1, 3 * self::MB);
		$rev = array_reverse($ev);
		$this->assertSame(Exfil::analyze($ev), Exfil::analyze($rev));
		$this->assertSame(Exfil::analyze($ev), Exfil::analyze($ev));
	}

	public function testGarbageEventsIgnored(): void {
		$this->assertSame([], Exfil::analyze([['type' => 'nope', 'ts' => 1], ['type' => 'download'], 'x', []]));
	}
}
