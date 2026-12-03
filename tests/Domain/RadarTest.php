<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\Radar;
use OCA\Rewind\Tests\TestCase;

class RadarTest extends TestCase {
	public function testRisk(): void {
		$this->assertSame(100, Radar::risk('write', 8));
		$this->assertTrue(Radar::risk('write', 1) >= 85);
		$this->assertTrue(Radar::risk('rename', 2) >= 80);
		$this->assertTrue(Radar::risk('write', 0) < 35);
		$this->assertTrue(Radar::risk('trash_purge', 0) >= 55);
		$this->assertTrue(Radar::risk('download', 0, 1000) < 35);
		$this->assertTrue(Radar::risk('unknown', 0) <= 10);
	}

	public function testKind(): void {
		$this->assertSame('decoy', Radar::kind('write', 8 | 1));
		$this->assertSame('encrypted', Radar::kind('write', 1));
		$this->assertSame('ransom_name', Radar::kind('create', 2));
		$this->assertSame('download', Radar::kind('download', 0));
		$this->assertSame('share', Radar::kind('share_link', 0));
		$this->assertSame('delete', Radar::kind('ver_delete', 0));
		$this->assertSame('change', Radar::kind('write', 0));
	}

	public function testBuildGroupsDevicesAndHidesPaths(): void {
		$rows = [
			['id' => 3, 'uid' => 'bob', 'action' => 'write', 'path' => '/Secret/plan.docx', 'ts' => 130, 'client' => 'b', 'ua' => 'Mozilla/5.0', 'flags' => 1, 'size' => 4096, 'rewind' => false],
			['id' => 2, 'uid' => 'alice', 'action' => 'create', 'path' => '/a.txt', 'ts' => 120, 'client' => 'a', 'ua' => 'mirall/3.1', 'flags' => 0, 'size' => 10, 'rewind' => false],
			['id' => 1, 'uid' => 'alice', 'action' => 'create', 'path' => '/b.txt', 'ts' => 100, 'client' => 'a', 'ua' => 'mirall/3.1', 'flags' => 0, 'size' => 10, 'rewind' => false],
		];
		$r = Radar::build($rows, 200, false, ['bob|b' => true]);
		$this->assertCount(2, $r['devices']);
		$this->assertSame('bob · Browser', $r['devices'][0]['label']);
		$this->assertTrue($r['devices'][0]['frozen']);
		$this->assertCount(3, $r['events']);
		$this->assertSame('', $r['events'][2]['name']);
		$this->assertSame('encrypted', $r['events'][2]['kind']);
		$own = Radar::build($rows, 200, true, [], 1);
		$this->assertCount(2, $own['events']);
		$this->assertSame('a.txt', $own['events'][0]['name']);
		$this->assertSame('Rewind drill', Radar::deviceLabel('x', 'rwdrill'));
	}
}
