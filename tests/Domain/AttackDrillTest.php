<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\AttackDrill;
use OCA\Rewind\Domain\Entropy;
use OCA\Rewind\Domain\Signals;
use OCA\Rewind\Tests\TestCase;

class AttackDrillTest extends TestCase {
	public function testSampleFiles(): void {
		$f = AttackDrill::sampleFiles();
		$this->assertCount(12, $f);
		foreach ($f as $x) {
			$this->assertTrue(strlen($x['content']) >= 2048, $x['name']);
			$this->assertFalse(Signals::ransomName($x['name']), $x['name'] . ' must look harmless');
		}
		$this->assertSame($f, AttackDrill::sampleFiles(), 'deterministic');
		$this->assertCount(12, array_unique(array_column($f, 'name')));
	}

	public function testAttackLooksLikeRansomware(): void {
		$f = AttackDrill::sampleFiles()[0];
		$enc = AttackDrill::encrypt($f['content'], 'k');
		$this->assertTrue(Entropy::looksEncrypted('txt', substr($enc, 0, 4096)), 'encrypted looking');
		$this->assertFalse(Entropy::looksEncrypted('txt', substr($f['content'], 0, 4096)), 'plain text is not');
		$this->assertTrue(Signals::ransomName(AttackDrill::lockedName($f['name'])));
		$this->assertTrue(Signals::ransomNote(AttackDrill::NOTE_NAME));
		$plan = AttackDrill::plan();
		$this->assertCount(12, $plan);
		$this->assertSame(1, count(array_filter($plan, fn ($s) => $s['note'])));
		$this->assertSame(['inplace', 'copy'], [$plan[0]['style'], $plan[1]['style']]);
	}

	public function testSandbox(): void {
		$this->assertTrue(AttackDrill::insideSandbox('/Rewind-Drill/run-1'));
		$this->assertTrue(AttackDrill::insideSandbox('Rewind-Drill/run-1/a.txt'));
		$this->assertFalse(AttackDrill::insideSandbox('/Rewind-Drill'));
		$this->assertFalse(AttackDrill::insideSandbox('/Rewind-Drill/../Documents'));
		$this->assertFalse(AttackDrill::insideSandbox('/Rewind-Drill-evil/x'));
		$this->assertFalse(AttackDrill::insideSandbox('/Documents'));
		$this->assertFalse(AttackDrill::insideSandbox('/'));
		$this->assertFalse(AttackDrill::insideSandbox('/Rewind-Drill/..'));
	}

	public function testVerdict(): void {
		$m = ['mode' => 'client', 'detectMs' => 1800, 'freezeMs' => 2100, 'blocked' => true, 'encrypted' => 5, 'total' => 12, 'restored' => 12, 'restoreTotal' => 12, 'exact' => true, 'extra' => 0];
		$v = AttackDrill::verdict($m);
		$this->assertSame('good', $v['level']);
		$this->assertSame(['detect' => '1.8', 'freeze' => '2.1', 'restored' => '12/12'], $v['headline']);
		$this->assertContains('freeze_blocks_writes', $v['facts']);
		$w = AttackDrill::verdict(['freezeMs' => null, 'blocked' => null, 'encrypted' => 12] + $m);
		$this->assertSame('warn', $w['level']);
		$this->assertContains('switch_to_freeze', $w['advice']);
		$b = AttackDrill::verdict(['detectMs' => null, 'freezeMs' => null, 'blocked' => null] + $m);
		$this->assertSame('bad', $b['level']);
		$this->assertSame('bad', AttackDrill::verdict(['restored' => 10, 'exact' => false] + $m)['level']);
		$this->assertSame('bad', AttackDrill::verdict(['blocked' => false] + $m)['level']);
		$this->assertNull(AttackDrill::verdict(['detectMs' => null, 'freezeMs' => null] + $m)['headline']['freeze']);
	}
}
