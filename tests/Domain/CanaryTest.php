<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\Canary;
use OCA\Rewind\Domain\Detector;
use OCA\Rewind\Domain\Entropy;
use OCA\Rewind\Domain\RewindPlanner;
use OCA\Rewind\Service\CanaryService;
use OCA\Rewind\Tests\TestCase;

final class CanaryTest extends TestCase {
	private const PY = 'Python-urllib/3.13';
	private const DESKTOP = 'Mozilla/5.0 (Windows) mirall/3.14.1 (build 1) (Nextcloud, windows-10.0 ClientArchitecture: x86_64)';
	private const ANDROID = 'Mozilla/5.0 (Android) Nextcloud-android/3.30.0';
	private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

	public function testNames(): void {
		foreach (Canary::NAMES as $n) {
			$this->assertTrue(Canary::isCanary($n), $n);
			$this->assertTrue(Canary::isCanaryPath('/Documents/' . $n));
			$this->assertFalse(Canary::isDerivative($n), 'a decoy is not its own derivative');
			$this->assertTrue(str_starts_with($n, '!'), 'sorts first');
			$this->assertFalse(str_starts_with($n, '.'), 'hidden files are not synced by the desktop client');
		}
		$this->assertFalse(Canary::isCanary('budget.docx'));
		$this->assertTrue(Canary::isDerivative('!Rewind-canary (do not edit).pdf.locked'));
		$this->assertTrue(Canary::isDerivative('!Rewind-canary (do not edit).docx.[id-1A2B].[x@y.z].lockbit'));
		$this->assertTrue(Canary::isDerivative('!Rewind-canary (do not edit).encrypted'));
		$this->assertFalse(Canary::isDerivative('Rewind-canary notes.txt'));
	}

	public function testBrowserDetection(): void {
		$this->assertTrue(Canary::isBrowser(self::BROWSER));
		$this->assertTrue(Canary::isBrowser('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'));
		$this->assertFalse(Canary::isBrowser(self::DESKTOP), 'desktop client also says Mozilla');
		$this->assertFalse(Canary::isBrowser(self::ANDROID));
		$this->assertFalse(Canary::isBrowser(self::PY));
		$this->assertFalse(Canary::isBrowser('Microsoft-WebDAV-MiniRedir/10.0.19045'));
		$this->assertFalse(Canary::isBrowser(''));
	}

	public function testDeviceTouchingADecoyIsHard(): void {
		$c = '/' . Canary::NAMES[1];
		$this->assertSame('hard', Canary::classify('write', $c, null, self::PY), 'in-place encryption');
		$this->assertSame('hard', Canary::classify('write', '/Photos/' . Canary::NAMES[0], null, self::DESKTOP));
		$this->assertSame('hard', Canary::classify('rename', $c . '.locked', $c, self::DESKTOP), 'renamed by ransomware');
		$this->assertSame('hard', Canary::classify('rename', '/x7Gq2.crypt', $c, self::PY), 'renamed to a random name');
		$this->assertSame('hard', Canary::classify('create', $c . '.locked', null, self::PY), 'encrypted copy next to the decoy');
		$this->assertSame('hard', Canary::classify('delete', $c, null, self::PY), 'deleted by a device');
		$this->assertSame('hard', Canary::classify('delete', $c, null, self::ANDROID));
	}

	public function testOwnerInTheWebInterfaceIsSoft(): void {
		$c = '/' . Canary::NAMES[0];
		$this->assertSame('soft', Canary::classify('delete', $c, null, self::BROWSER));
		$this->assertSame('soft', Canary::classify('rename', '/Old stuff.docx', $c, self::BROWSER));
		$this->assertSame('soft', Canary::classify('write', $c, null, self::BROWSER));
	}

	public function testHarmlessEventsDoNotTrigger(): void {
		$c = '/' . Canary::NAMES[0];
		$this->assertNull(Canary::classify('create', $c, null, self::DESKTOP), 'creating the exact name (restore from trash, first upload) is harmless');
		$this->assertNull(Canary::classify('copy', '/Backup/' . Canary::NAMES[0], null, self::PY), 'a copy changes nothing');
		$this->assertNull(Canary::classify('write', '/report.docx', null, self::PY));
		$this->assertNull(Canary::classify('rename', $c, '/old.docx', self::PY), 'renaming something into the decoy name');
		$this->assertNull(Canary::classify('delete', '/notes.txt', null, self::PY));
	}

	public function testDetectorFreezesOnASingleDecoy(): void {
		$r = Detector::score(['writes' => 1, 'canary' => 1]);
		$this->assertSame('freeze', Detector::level($r['score']), 'no volume threshold');
		$this->assertContains('canary', $r['reasons']);
		$this->assertSame('freeze', Detector::level($r['score'], 40, 100), 'even with the strictest freeze level');
		$this->assertSame(0, Detector::score(['writes' => 1])['score']);
	}

	public function testPlanSkipsDecoyNoise(): void {
		$c = '/' . Canary::NAMES[1];
		$steps = [
			['type' => 'restore', 'path' => $c, 'file_id' => 1, 'deleted' => 10, 'ts' => 10],
			['type' => 'trash', 'path' => '/Documents/' . Canary::NAMES[0], 'file_id' => 2, 'ts' => 9],
			['type' => 'rollback', 'path' => '/Documents/' . Canary::NAMES[1], 'file_id' => 3, 'ts' => 8],
			['type' => 'rollback', 'path' => '/a.txt', 'file_id' => 4, 'ts' => 7],
			['type' => 'trash', 'path' => $c . '.locked', 'file_id' => 5, 'ts' => 6],
		];
		$out = Canary::adjustPlan($steps, fn () => false);
		$this->assertCount(3, $out);
		$this->assertSame(['rollback', 'rollback', 'trash'], array_column($out, 'type'));
		$this->assertSame($c . '.locked', $out[2]['path'], 'the encrypted copy goes to the trash');
		$this->assertSame(['rename' => 0, 'restore' => 0, 'trash' => 1, 'rollback' => 2], RewindPlanner::count($out));
	}

	public function testRenamedDecoyWhenAFreshOneExists(): void {
		$c = '/' . Canary::NAMES[0];
		$step = ['type' => 'rename', 'from' => $c . '.locked', 'to' => $c, 'file_id' => 9, 'ts' => 5];
		$this->assertSame('rename', Canary::adjustPlan([$step], fn () => false)[0]['type'], 'no fresh decoy yet: rename back');
		$out = Canary::adjustPlan([$step], fn (string $p) => $p === $c);
		$this->assertSame('trash', $out[0]['type'], 'fresh decoy exists: the renamed copy goes to the trash');
		$this->assertSame($c . '.locked', $out[0]['path']);
		$other = ['type' => 'rename', 'from' => '/b.txt', 'to' => '/a.txt', 'file_id' => 1, 'ts' => 5];
		$this->assertSame($other, Canary::adjustPlan([$other], fn () => true)[0], 'other renames untouched');
	}

	public function testLocations(): void {
		$exists = fn (string $f) => in_array($f, ['Documents', 'Photos'], true);
		$this->assertSame(['/', '/Documents', '/Photos'], Canary::locations(['Documents', 'Photos', 'Missing'], $exists));
		$this->assertSame(['/'], Canary::locations([], $exists));
		$this->assertSame(['/', '/Documents'], Canary::locations(['/Documents/', '../Documents', 'Documents/sub', ''], $exists), 'top level only, no traversal, no duplicates');
	}

	public function testDecoyContentIsARealDocument(): void {
		$pdf = CanaryService::pdf('Hello (world)');
		$this->assertTrue(str_starts_with($pdf, '%PDF-1.4'));
		$this->assertTrue(str_ends_with($pdf, "%%EOF\n"));
		$this->assertStringContainsString('(Hello \\(world\\)) Tj', $pdf);
		$this->assertSame(true, Entropy::magicOk('pdf', $pdf));
		$this->assertFalse(Entropy::looksEncrypted('pdf', str_pad($pdf, 2048, ' ')), 'the shield does not flag its own decoys');
		$docx = CanaryService::docx('Hello');
		if ($docx !== null) {
			$this->assertTrue(str_starts_with($docx, "PK\x03\x04"));
			$this->assertFalse(Entropy::looksEncrypted('docx', $docx));
		}
		// a startxref that points at the xref table
		preg_match('/startxref\n(\d+)/', $pdf, $m);
		$this->assertSame('xref', substr($pdf, (int)$m[1], 4));
	}
}
