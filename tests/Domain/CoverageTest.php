<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\Coverage;
use OCA\Rewind\Tests\TestCase;

final class CoverageTest extends TestCase {
	private const NOW = 1764400000;

	private function facts(array $o = []): array {
		return $o + ['versions_app' => true, 'trash_app' => true, 'versions' => '30, auto', 'trash' => '30, auto', 'cron_mode' => 'cron', 'last_cron' => self::NOW - 300, 'now' => self::NOW];
	}

	private function ids(array $r, string $level): array {
		return array_values(array_map(fn ($i) => $i['id'], array_filter($r['items'], fn ($i) => $i['level'] === $level)));
	}

	public function testParseRetention(): void {
		$a = Coverage::parseRetention('auto');
		$this->assertTrue($a['auto'] && $a['valid'] && $a['min'] === null && $a['max'] === null);
		$this->assertSame(Coverage::parseRetention('')['auto'], true, 'empty = default auto');
		$this->assertSame(30, Coverage::parseRetention('30, auto')['min']);
		$this->assertSame(null, Coverage::parseRetention('30, auto')['max']);
		$this->assertSame(5, Coverage::parseRetention('auto, 5')['max']);
		$d = Coverage::parseRetention(' 10 , 60 ');
		$this->assertSame([10, 60, false], [$d['min'], $d['max'], $d['auto']]);
		$this->assertSame(20, Coverage::parseRetention('20, 3')['max'], 'max below min is raised to min');
		$this->assertTrue(Coverage::parseRetention('disabled')['disabled']);
		$this->assertFalse(Coverage::parseRetention('forever')['valid']);
		$this->assertFalse(Coverage::parseRetention('30')['valid']);
		$this->assertFalse(Coverage::parseRetention('1,2,3')['valid']);
	}

	public function testMaxDays(): void {
		$this->assertSame(30, Coverage::maxDays(Coverage::parseRetention('auto'), 'trash'), 'trash auto = 30 days');
		$this->assertSame(null, Coverage::maxDays(Coverage::parseRetention('auto'), 'versions'), 'versions auto: no fixed limit');
		$this->assertSame(null, Coverage::maxDays(Coverage::parseRetention('30, auto'), 'trash'));
		$this->assertSame(null, Coverage::maxDays(Coverage::parseRetention('disabled'), 'trash'), 'disabled = kept forever');
		$this->assertSame(14, Coverage::maxDays(Coverage::parseRetention('auto, 14'), 'versions'));
	}

	public function testRecommendedSetupIsGood(): void {
		$r = Coverage::evaluate($this->facts());
		$this->assertSame('ok', $r['status']);
		$this->assertSame(null, $r['reachDays'], 'no fixed limit');
		$this->assertSame([], $this->ids($r, 'warn'));
		$this->assertSame('30, auto', $r['recommended']['versions_retention_obligation']);
	}

	public function testDefaultsGiveHints(): void {
		$r = Coverage::evaluate($this->facts(['versions' => 'auto', 'trash' => 'auto']));
		$this->assertSame('ok', $r['status'], 'defaults work, only hints');
		$this->assertSame(['versions_thinned', 'trash_auto'], $this->ids($r, 'info'));
		$this->assertSame(30, $r['reachDays']);
	}

	public function testShortRetentionIsBad(): void {
		$r = Coverage::evaluate($this->facts(['trash' => 'auto, 3']));
		$this->assertSame('bad', $r['status']);
		$this->assertSame(['trash_short'], $this->ids($r, 'bad'));
		$this->assertSame(3, $r['reachDays']);
		$fix = array_values(array_filter($r['items'], fn ($i) => $i['id'] === 'trash_short'))[0]['fix'];
		$this->assertStringContainsString('trashbin_retention_obligation --value="30, auto"', $fix);
		$w = Coverage::evaluate($this->facts(['versions' => '1, 14']));
		$this->assertSame('warn', $w['status']);
		$this->assertSame(['versions_short'], $this->ids($w, 'warn'));
		$this->assertSame(14, $w['reachDays']);
	}

	public function testMissingAppsAreBad(): void {
		$r = Coverage::evaluate($this->facts(['versions_app' => false]));
		$this->assertSame('bad', $r['status']);
		$this->assertContains('versions_off', $this->ids($r, 'bad'));
		$this->assertSame(0, $r['reachDays']);
		$this->assertContains('trash_off', $this->ids(Coverage::evaluate($this->facts(['trash_app' => false])), 'bad'));
	}

	public function testBackgroundJobs(): void {
		$this->assertSame(['cron_mode'], $this->ids(Coverage::evaluate($this->facts(['cron_mode' => 'ajax'])), 'warn'));
		$this->assertSame(['cron_mode'], $this->ids(Coverage::evaluate($this->facts(['cron_mode' => ''])), 'warn'), 'unset = ajax');
		$stale = Coverage::evaluate($this->facts(['last_cron' => self::NOW - 3 * 86400]));
		$this->assertSame(['cron_stale'], $this->ids($stale, 'warn'));
		$this->assertSame(72, $stale['items'][2]['params']['hours']);
	}

	public function testUser(): void {
		$u = Coverage::user(200, 50, self::NOW - 10 * 86400, null, self::NOW);
		$this->assertSame(25, $u['pct']);
		$this->assertSame(10, $u['reachDays'], 'the journal is 10 days old');
		$u = Coverage::user(200, 50, self::NOW - 100 * 86400, 30, self::NOW);
		$this->assertSame(30, $u['reachDays'], 'the server deletes after 30 days');
		$this->assertSame(self::NOW - 30 * 86400, $u['reachFrom']);
		$this->assertSame(null, Coverage::user(0, 0, null, 30, self::NOW)['pct'], 'no files');
		$this->assertSame(null, Coverage::user(0, 0, null, 30, self::NOW)['reachDays'], 'no journal yet');
		$this->assertSame(100, Coverage::user(3, 5, null, null, self::NOW)['pct'], 'never above 100');
	}

	public function testStorageUser(): void {
		$this->assertSame('alice', Coverage::storageUser('home::alice'));
		$this->assertSame('bob@x.org', Coverage::storageUser('object::user:bob@x.org'));
		$this->assertSame(null, Coverage::storageUser('local::/var/www/html/data/'));
		$this->assertSame(null, Coverage::storageUser('object::store:amazon::bucket'));
	}
}
