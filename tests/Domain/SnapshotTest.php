<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\Snapshot;
use OCA\Rewind\Tests\TestCase;

final class SnapshotTest extends TestCase {
	private function noise(int $n): string {
		$s = '';
		mt_srand(42);
		for ($i = 0; $i < $n; $i++) {
			$s .= chr(mt_rand(0, 255));
		}
		mt_srand();
		return $s;
	}

	public function testKinds(): void {
		$this->assertSame('text', Snapshot::kind('/a/notes.md', 'text/markdown', "# Title\nhello"));
		$this->assertSame('text', Snapshot::kind('/a/data', 'text/plain', 'plain'));
		$this->assertSame('image', Snapshot::kind('/p/x.png', 'image/png', "\x89PNG\r\n\x1a\n...."));
		$this->assertSame('image', Snapshot::kind('/p/x.JPG', 'image/jpeg', "\xFF\xD8\xFF\xE0...."));
		$this->assertSame('binary', Snapshot::kind('/p/x.png', 'image/png', $this->noise(64)), 'encrypted png is no image');
		$this->assertSame('binary', Snapshot::kind('/a/b.txt', 'text/plain', "ab\0cd"), 'NUL byte');
		$this->assertSame('binary', Snapshot::kind('/a/b.pdf', 'application/pdf', '%PDF-1.7'));
	}

	public function testIsTextAcceptsACutMultibyteCharacter(): void {
		$this->assertTrue(Snapshot::isText('caffè'));
		$this->assertTrue(Snapshot::isText(substr('caffè', 0, -1)));
		$this->assertFalse(Snapshot::isText("\xFF\xFE\xFD\xFC\xFB"));
	}

	public function testFingerprint(): void {
		$plain = Snapshot::fingerprint('/a.txt', str_repeat("The quick brown fox jumps over the lazy dog.\n", 60));
		$this->assertFalse($plain['encrypted']);
		$this->assertTrue($plain['entropy'] < 5.0);
		$enc = Snapshot::fingerprint('/a.txt', $this->noise(4096));
		$this->assertTrue($enc['encrypted']);
		$this->assertTrue($enc['entropy'] > 7.5);
		$this->assertFalse(Snapshot::fingerprint('/photo.jpg.locked', $this->noise(4096))['magic'], 'judged as the jpg it was');
		$this->assertTrue(Snapshot::fingerprint('/photo.jpg.locked', $this->noise(4096))['encrypted']);
		$this->assertTrue(Snapshot::fingerprint('/doc.pdf', '%PDF-1.7' . $this->noise(4000))['magic']);
		$this->assertFalse(Snapshot::fingerprint('/doc.pdf', '%PDF-1.7' . $this->noise(4000))['encrypted'], 'compressed but valid pdf');
	}

	public function testVerdict(): void {
		$a = ['hash' => 'x', 'encrypted' => false];
		$this->assertSame('same', Snapshot::verdict($a, $a));
		$this->assertSame('changed', Snapshot::verdict($a, ['hash' => 'y', 'encrypted' => false]));
		$this->assertSame('encrypted', Snapshot::verdict($a, ['hash' => 'y', 'encrypted' => true]));
		$this->assertSame('recovered', Snapshot::verdict(['hash' => 'y', 'encrypted' => true], $a));
		$this->assertSame('added', Snapshot::verdict(null, $a));
		$this->assertSame('removed', Snapshot::verdict($a, null));
	}
}
