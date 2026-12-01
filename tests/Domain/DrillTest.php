<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\Drill;
use OCA\Rewind\Tests\TestCase;

final class DrillTest extends TestCase {
	private function cands(int $changed, int $other): array {
		$c = [];
		for ($i = 1; $i <= $changed; $i++) {
			$c[] = ['id' => $i, 'path' => "/c$i.txt", 'changed' => true];
		}
		for ($i = 1; $i <= $other; $i++) {
			$c[] = ['id' => 1000 + $i, 'path' => "/o$i.txt", 'changed' => false];
		}
		return $c;
	}

	public function testPickIsDeterministicDistinctAndCapped(): void {
		$c = $this->cands(50, 50);
		$a = Drill::pick($c, 24, 7);
		$this->assertCount(24, $a);
		$this->assertSame($a, Drill::pick($c, 24, 7));
		$this->assertCount(24, array_unique(array_column($a, 'id')));
		$this->assertTrue(Drill::pick($c, 24, 7) !== Drill::pick($c, 24, 8), 'another seed, another sample');
	}

	public function testPickPrefersChangedFilesButMixes(): void {
		$a = Drill::pick($this->cands(50, 50), 24, 1);
		$changed = count(array_filter($a, fn ($x) => $x['changed']));
		$this->assertSame(16, $changed);
		$this->assertCount(24, Drill::pick($this->cands(3, 50), 24, 1), 'fills up with other files');
		$this->assertCount(24, Drill::pick($this->cands(50, 2), 24, 1), 'fills up with changed files');
	}

	public function testPickSkipsDuplicatesDecoysAndRansomLeftovers(): void {
		$c = [['id' => 1, 'path' => '/a.txt', 'changed' => true], ['id' => 1, 'path' => '/a.txt', 'changed' => false], ['id' => 2, 'path' => '/!Rewind-canary (do not edit).pdf', 'changed' => true], ['id' => 3, 'path' => '/x.docx.locked', 'changed' => true], ['id' => 4, 'path' => '/README_DECRYPT.txt', 'changed' => true]];
		$this->assertCount(1, Drill::pick($c, 10, 1));
	}

	public function testJudge(): void {
		$clean = str_repeat('hello world ', 200);
		$this->assertSame('ok', Drill::judge(['kind' => 'version', 'path' => '/a.txt', 'read' => 10, 'size' => 10, 'head' => $clean]));
		$this->assertSame('size_mismatch', Drill::judge(['kind' => 'version', 'path' => '/a.txt', 'read' => 9, 'size' => 10, 'head' => $clean]));
		$this->assertSame('unreadable', Drill::judge(['kind' => 'trash', 'error' => 'unreadable']));
		$this->assertSame('no_history', Drill::judge(['kind' => 'current', 'error' => null]));
		mt_srand(3);
		$noise = '';
		for ($i = 0; $i < 4096; $i++) {
			$noise .= chr(mt_rand(0, 255));
		}
		mt_srand();
		$this->assertSame('encrypted', Drill::judge(['kind' => 'version', 'path' => '/a.txt', 'read' => 4096, 'size' => 4096, 'head' => $noise]), 'the oldest version is already encrypted');
	}

	public function testSummaryScoreAndOldest(): void {
		$r = [
			['outcome' => 'ok', 'kind' => 'version', 'ts' => 500], ['outcome' => 'ok', 'kind' => 'version', 'ts' => 300], ['outcome' => 'ok', 'kind' => 'trash', 'ts' => 100],
			['outcome' => 'no_history', 'kind' => 'current'], ['outcome' => 'unreadable', 'kind' => 'version', 'ts' => 50],
		];
		$s = Drill::summary($r);
		$this->assertSame(5, $s['sampled']);
		$this->assertSame(3, $s['ok']);
		$this->assertSame(1, $s['bad']);
		$this->assertSame(1, $s['neutral']);
		$this->assertSame(75, $s['score']);
		$this->assertSame('bad', $s['level']);
		$this->assertSame(300, $s['oldest'], 'oldest proven version, not trash and not failed');
	}

	public function testLevels(): void {
		$this->assertSame('none', Drill::summary([])['level']);
		$this->assertNull(Drill::summary([['outcome' => 'no_history', 'kind' => 'current']])['score']);
		$this->assertSame('good', Drill::level(100));
		$this->assertSame('good', Drill::level(95));
		$this->assertSame('warn', Drill::level(80));
		$this->assertSame('bad', Drill::level(79));
	}
}
