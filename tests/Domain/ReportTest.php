<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\Report;
use OCA\Rewind\Tests\TestCase;

final class ReportTest extends TestCase {
	private function row(int $ts, string $action, string $path, int $flags = 0, string $client = 'evil', ?int $op = null): array {
		return ['ts' => $ts, 'action' => $action, 'path' => $path, 'old_path' => null, 'flags' => $flags, 'client' => $client, 'op_id' => $op];
	}

	private function rows(): array {
		return [
			$this->row(1000, 'write', '/docs/a.txt', 0, 'laptop'),
			$this->row(1010, 'create', '/docs/a.txt.locked', 2),
			$this->row(1011, 'delete', '/docs/a.txt'),
			$this->row(1070, 'create', '/docs/b.pdf.locked', 3),
			$this->row(1071, 'create', '/docs/README_DECRYPT.txt', 4),
			$this->row(1200, 'delete', '/docs/a.txt.locked', 0, 'rewind', 9),
		];
	}

	public function testTimelineBucketsPerMinute(): void {
		$t = Report::timeline($this->rows(), 960, 1260, 60);
		$this->assertCount(6, $t);
		$this->assertSame(960, $t[0]['ts']);
		$this->assertSame(['ts' => 960, 'total' => 3, 'flagged' => 1, 'create' => 1, 'write' => 1, 'rename' => 0, 'delete' => 1, 'copy' => 0, 'rewind' => 0], $t[0]);
		$this->assertSame(2, $t[1]['total']);
		$this->assertSame(2, $t[1]['flagged']);
		$this->assertSame(1, $t[4]['rewind'], 'rewind events counted apart');
		$this->assertSame(0, $t[4]['total']);
	}

	public function testTimelineIsCapped(): void {
		$this->assertTrue(count(Report::timeline([], 0, 86400 * 30, 60)) <= 2001);
	}

	public function testSignals(): void {
		$this->assertSame(['encrypted_content', 'ransom_names'], Report::signals(3));
		$this->assertSame([], Report::signals(0));
		$this->assertSame(['canary'], Report::signals(8));
	}

	public function testAffectedOnlyAttackerFlaggedFirst(): void {
		$a = Report::affected($this->rows(), 'evil');
		$this->assertCount(4, $a);
		$paths = array_column($a, 'path');
		$this->assertNotContains('/docs/a.txt.locked', array_slice($paths, 3), 'flagged rows first');
		$this->assertSame('/docs/a.txt', $paths[3]);
		$this->assertSame('delete', $a[3]['action']);
		$this->assertSame('/docs/README_DECRYPT.txt', $paths[0]);
	}

	public function testMomentsAndTimeToContain(): void {
		$inc = ['client' => 'evil', 'started' => 1010, 'lastSeen' => 1080];
		$m = Report::moments($inc, $this->rows(), [['started' => 1075, 'ended' => 1300, 'client' => 'evil']], ['created' => 1200, 'counts' => ['restore' => 2, 'trash' => 3]]);
		$this->assertSame(['first_change', 'first_suspicious', 'attack_start', 'frozen_device', 'last_seen', 'rewound', 'unfrozen'], array_column($m, 'what'));
		$this->assertSame(5, $m[5]['n']);
		$this->assertSame(65, Report::timeToContain($m));
		$this->assertNull(Report::timeToContain(Report::moments($inc, $this->rows(), [], null)));
		$whole = Report::moments($inc, [], [['started' => 1020, 'ended' => null, 'client' => null]], null);
		$this->assertContains('frozen_account', array_column($whole, 'what'));
	}
}
