<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\Posture;
use OCA\Rewind\Tests\TestCase;

final class PostureTest extends TestCase {
	private function good(): array {
		return [
			'shieldMode' => 'freeze_account', 'decoysEnabled' => true,
			'coverage' => ['versionsEnabled' => true, 'trashEnabled' => true, 'retentionDays' => 45, 'filesWithVersionsPct' => 100],
			'lastDrill' => ['ageDays' => 5, 'ok' => true], 'cronMode' => 'cron', 'alertEmailSet' => true, 'webhookSet' => true,
			'twofactorPct' => 100, 'appPasswords' => [['ageDays' => 20, 'lastUsedDays' => 1]], 'adminCount' => 2,
			'publicLinks' => ['total' => 4, 'noPassword' => 0, 'noExpiry' => 0], 'incidentsOpen' => 0, 'frozenAccounts' => 0,
			'lockdownActive' => false, 'journalIntegrity' => 'ok',
		];
	}

	private function check(array $r, string $id): array {
		foreach ($r['checks'] as $c) {
			if ($c['id'] === $id) {
				return $c;
			}
		}
		$this->fail("no check $id");
	}

	public function testPerfect(): void {
		$r = Posture::assess($this->good());
		$this->assertSame(100, $r['score']);
		$this->assertSame('A', $r['grade']);
		$this->assertFalse($r['capped']);
		$this->assertSame(1.0, $r['confidence']);
		$this->assertCount(count(Posture::CHECKS), $r['checks']);
		foreach ($r['checks'] as $c) {
			$this->assertSame('ok', $c['status'], $c['id']);
			$this->assertNull($c['fix']);
		}
	}

	public function testWorstCase(): void {
		$f = [
			'shieldMode' => 'off', 'decoysEnabled' => false,
			'coverage' => ['versionsEnabled' => false, 'trashEnabled' => false, 'retentionDays' => 0, 'filesWithVersionsPct' => 0],
			'lastDrill' => ['ageDays' => null, 'ok' => false], 'cronMode' => 'ajax', 'alertEmailSet' => false, 'webhookSet' => false,
			'twofactorPct' => 0, 'appPasswords' => [['ageDays' => 900, 'lastUsedDays' => null]], 'adminCount' => 20,
			'publicLinks' => ['total' => 10, 'noPassword' => 10, 'noExpiry' => 10], 'incidentsOpen' => 5, 'frozenAccounts' => 2,
			'lockdownActive' => true, 'journalIntegrity' => 'broken',
		];
		$r = Posture::assess($f);
		$this->assertTrue($r['score'] <= 5, (string)$r['score']);
		$this->assertSame('F', $r['grade']);
		$this->assertTrue($r['capped']);
		foreach (['shield_mode', 'decoys', 'versions', 'drill', 'cron', 'twofactor', 'journal_integrity', 'lockdown'] as $id) {
			$this->assertSame('bad', $this->check($r, $id)['status'], $id);
		}
	}

	public function testFixShapes(): void {
		$r = Posture::assess(['shieldMode' => 'off', 'adminCount' => 9, 'cronMode' => 'ajax', 'decoysEnabled' => false, 'twofactorPct' => 10]);
		$this->assertSame(['kind' => 'setting', 'key' => 'shield_mode', 'value' => 'freeze_device', 'textKey' => 'posture.shield_mode.fix'], $this->check($r, 'shield_mode')['fix']);
		$this->assertSame(['kind' => 'manual', 'textKey' => 'posture.admin_count.fix'], $this->check($r, 'admin_count')['fix']);
		$this->assertSame(['kind' => 'link', 'key' => 'twofactor', 'textKey' => 'posture.twofactor.fix'], $this->check($r, 'twofactor')['fix']);
		$this->assertSame(true, $this->check($r, 'decoys')['fix']['value']);
	}

	public function testMissingFactsAreExcludedFairly(): void {
		$full = Posture::assess($this->good());
		$f = $this->good();
		unset($f['twofactorPct'], $f['webhookSet']);
		$f['lastDrill'] = null;
		$f['coverage']['retentionDays'] = null;
		$r = Posture::assess($f);
		$this->assertSame(100, $r['score']);
		$this->assertSame('na', $this->check($r, 'twofactor')['status']);
		$this->assertSame(0.0, $this->check($r, 'twofactor')['points']);
		$this->assertTrue($r['confidence'] < 1.0);
		$this->assertSame('posture.na.detail', $this->check($r, 'drill')['detail']['key']);
		// an unknown bad fact still hurts proportionally, na does not
		$f['shieldMode'] = 'warn';
		$this->assertTrue(Posture::assess($f)['score'] < 100);
		// nothing known at all
		$e = Posture::assess([]);
		$this->assertSame(0, $e['score']);
		$this->assertSame(0.0, $e['confidence']);
	}

	public function testWeightedScoreMath(): void {
		$f = $this->good();
		$f['shieldMode'] = 'warn'; // 15 * 0.5 lost = 7.5 of 121
		$r = Posture::assess($f);
		$this->assertSame((int)round(100 * (121 - 7.5) / 121), $r['score']);
		$this->assertSame(7.5, $this->check($r, 'shield_mode')['points']);
		$sum = array_sum(array_column(Posture::assess([])['checks'], 'weight'));
		$this->assertSame(121, $sum);
	}

	public function testCriticalCap(): void {
		$f = $this->good();
		$f['journalIntegrity'] = 'broken'; // loses only 8/121 but caps the grade
		$r = Posture::assess($f);
		$this->assertSame(Posture::CAP, $r['score']);
		$this->assertSame('C', $r['grade']);
		$this->assertTrue($r['capped']);
		$f['journalIntegrity'] = 'unknown';
		$this->assertFalse(Posture::assess($f)['capped']);
	}

	public function testGradeEdges(): void {
		$this->assertSame('A', Posture::grade(90));
		$this->assertSame('B', Posture::grade(89));
		$this->assertSame('B', Posture::grade(80));
		$this->assertSame('C', Posture::grade(79));
		$this->assertSame('C', Posture::grade(65));
		$this->assertSame('D', Posture::grade(64));
		$this->assertSame('D', Posture::grade(50));
		$this->assertSame('F', Posture::grade(49));
		$this->assertSame('F', Posture::grade(0));
	}

	public function testRetentionDrillAndCronEdges(): void {
		$s = fn (array $f, string $id) => $this->check(Posture::assess($f), $id)['status'];
		$this->assertSame('ok', $s(['coverage' => ['retentionDays' => 30]], 'retention'));
		$this->assertSame('warn', $s(['coverage' => ['retentionDays' => 29]], 'retention'));
		$this->assertSame('warn', $s(['coverage' => ['retentionDays' => 7]], 'retention'));
		$this->assertSame('bad', $s(['coverage' => ['retentionDays' => 6]], 'retention'));
		$this->assertSame('ok', $s(['lastDrill' => ['ageDays' => 30, 'ok' => true]], 'drill'));
		$this->assertSame('warn', $s(['lastDrill' => ['ageDays' => 31, 'ok' => true]], 'drill'));
		$this->assertSame('bad', $s(['lastDrill' => ['ageDays' => 90, 'ok' => true]], 'drill'));
		$this->assertSame('bad', $s(['lastDrill' => ['ageDays' => 1, 'ok' => false]], 'drill'));
		$this->assertSame('warn', $s(['cronMode' => 'webcron'], 'cron'));
		$this->assertSame('ok', $s(['adminCount' => 3], 'admin_count'));
		$this->assertSame('warn', $s(['adminCount' => 4], 'admin_count'));
		$this->assertSame('bad', $s(['adminCount' => 7], 'admin_count'));
		$this->assertSame('warn', $s(['webhookSet' => false], 'webhook'));
	}

	public function testAppPasswordsAndLinks(): void {
		$f = ['appPasswords' => [['ageDays' => 10, 'lastUsedDays' => 0], ['ageDays' => 200, 'lastUsedDays' => 1], ['ageDays' => 40, 'lastUsedDays' => null], ['ageDays' => 10, 'lastUsedDays' => 100]]];
		$c = $this->check(Posture::assess($f), 'app_passwords');
		$this->assertSame(['total' => 4, 'stale' => 3], $c['detail']['params']);
		$this->assertSame('bad', $c['status']);
		$this->assertSame('ok', $this->check(Posture::assess(['appPasswords' => []]), 'app_passwords')['status']);
		$l = fn (int $t, int $np, int $ne) => $this->check(Posture::assess(['publicLinks' => ['total' => $t, 'noPassword' => $np, 'noExpiry' => $ne]]), 'public_links');
		$this->assertSame('ok', $l(0, 0, 0)['status']);
		$this->assertSame('ok', $l(10, 0, 0)['status']);
		$this->assertSame('warn', $l(10, 0, 10)['status']); // no expiry only: 1-0.5/1.5 = .67
		$this->assertSame('bad', $l(10, 10, 0)['status']);
		$this->assertSame(['total' => 3, 'noPassword' => 3, 'noExpiry' => 0], $l(3, 99, 0)['detail']['params']);
	}

	public function testUserScope(): void {
		$u = Posture::assess($this->good(), Posture::USER);
		$ids = array_column($u['checks'], 'id');
		$this->assertSame(['versions', 'twofactor', 'app_passwords', 'public_links', 'incidents_open'], $ids);
		$this->assertSame('user', $u['scope']);
		$this->assertSame(100, $u['score']);
		// instance-level problems do not touch a user's score
		$f = $this->good();
		$f['shieldMode'] = 'off';
		$f['journalIntegrity'] = 'broken';
		$f['twofactorPct'] = 0;
		$r = Posture::assess($f, Posture::USER);
		$this->assertFalse($r['capped']);
		$this->assertSame((int)round(100 * 30 / 40), $r['score']);
	}

	public function testKeysAreDeclared(): void {
		$declared = Posture::translationKeys();
		$this->assertCount(count($declared), array_unique($declared));
		$scen = [$this->good(), ['shieldMode' => 'warn', 'cronMode' => 'webcron', 'adminCount' => 5, 'incidentsOpen' => 1, 'frozenAccounts' => 1, 'journalIntegrity' => 'unknown', 'lastDrill' => ['ageDays' => 50, 'ok' => true], 'webhookSet' => false]];
		foreach ($scen as $f) {
			foreach (['instance', 'user'] as $sc) {
				foreach (Posture::assess($f, $sc)['checks'] as $c) {
					$this->assertContains($c['title'], $declared);
					$this->assertContains($c['detail']['key'], $declared);
					if ($c['fix'] !== null) {
						$this->assertContains($c['fix']['textKey'], $declared);
					}
				}
			}
		}
	}

	public function testTrend(): void {
		$e = Posture::trend([]);
		$this->assertNull($e['latest']);
		$this->assertSame('flat', $e['direction']);
		$snaps = [
			['ts' => 300, 'score' => 60, 'checks' => [['id' => 'cron', 'status' => 'ok'], ['id' => 'drill', 'status' => 'bad'], ['id' => 'x', 'status' => 'warn']]],
			['ts' => 100, 'score' => 80],
			['ts' => 200, 'score' => 90, 'checks' => ['cron' => 'ok', 'drill' => 'ok', 'x' => 'bad']],
			['bogus' => 1],
		];
		$t = Posture::trend($snaps);
		$this->assertSame([100, 200, 300], array_column($t['points'], 'ts'));
		$this->assertSame(60, $t['latest']);
		$this->assertSame(90, $t['previous']);
		$this->assertSame(-30, $t['delta']);
		$this->assertSame('down', $t['direction']);
		$this->assertSame(60, $t['min']);
		$this->assertSame(90, $t['max']);
		$this->assertSame(76.7, $t['avg']);
		$this->assertSame(['drill'], $t['regressed']);
		$this->assertSame(['x'], $t['improved']);
		$this->assertSame('flat', Posture::trend([['ts' => 1, 'score' => 80], ['ts' => 2, 'score' => 81]])['direction']);
		$this->assertSame('up', Posture::trend([['ts' => 1, 'score' => 80], ['ts' => 2, 'score' => 82]])['direction']);
		$this->assertSame('flat', Posture::trend([['ts' => 1, 'score' => 80]])['direction']);
	}
}
