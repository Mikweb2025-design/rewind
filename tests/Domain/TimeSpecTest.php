<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\TimeSpec;
use OCA\Rewind\Tests\TestCase;

final class TimeSpecTest extends TestCase {
	private const NOW = 1764410400; // 2025-11-29 10:00:00 UTC

	private function bad(string $s, string $why = ''): void {
		try {
			TimeSpec::parse($s, self::NOW, new \DateTimeZone('UTC'));
			$this->fail('accepted "' . $s . '"');
		} catch (\InvalidArgumentException $e) {
			$this->assertTrue(true);
			if ($why !== '') {
				$this->assertStringContainsString($why, $e->getMessage());
			}
		}
	}

	public function testTimestamps(): void {
		$this->assertSame(1764400000, TimeSpec::parse('@1764400000', self::NOW));
		$this->assertSame(1764400000, TimeSpec::parse('1764400000', self::NOW));
	}

	public function testRelative(): void {
		$utc = new \DateTimeZone('UTC');
		$this->assertSame(self::NOW - 7200, TimeSpec::parse('2h', self::NOW, $utc));
		$this->assertSame(self::NOW - 5400, TimeSpec::parse('-90m', self::NOW, $utc));
		$this->assertSame(self::NOW - 90 * 60, TimeSpec::parse('90min', self::NOW, $utc));
		$this->assertSame(self::NOW - 3 * 86400, TimeSpec::parse('3 days ago', self::NOW, $utc));
		$this->assertSame(self::NOW - 86400, TimeSpec::parse('1 day', self::NOW, $utc));
		$this->assertSame(self::NOW - 2 * 604800, TimeSpec::parse('2w', self::NOW, $utc));
		$this->assertSame(self::NOW - 30, TimeSpec::parse(' 30 s ', self::NOW, $utc));
	}

	public function testAbsolute(): void {
		$this->assertSame(gmmktime(8, 30, 0, 11, 29, 2025), TimeSpec::parse('2025-11-29 08:30', self::NOW, new \DateTimeZone('UTC')));
		$this->assertSame(gmmktime(7, 30, 0, 11, 29, 2025), TimeSpec::parse('2025-11-29 08:30', self::NOW, new \DateTimeZone('Europe/Rome')), 'local time of the given zone');
		$this->assertSame(gmmktime(7, 0, 0, 11, 29, 2025), TimeSpec::parse('2025-11-29T08:00:00+01:00', self::NOW, new \DateTimeZone('UTC')), 'explicit offset wins');
		$this->assertSame(gmmktime(18, 0, 0, 11, 28, 2025), TimeSpec::parse('yesterday 18:00', self::NOW, new \DateTimeZone('UTC')), 'relative to now, not to the real clock');
	}

	public function testInvalid(): void {
		$this->bad('', 'empty');
		$this->bad('soon', 'cannot read');
		$this->bad('2099-01-01 00:00', 'future');
		$this->bad('tomorrow', 'future');
	}

	public function testPath(): void {
		$this->assertSame('/Docs/a.txt', TimeSpec::path('Docs/a.txt'));
		$this->assertSame('/Docs', TimeSpec::path('/Docs/'));
		$this->assertSame('/Docs/sub', TimeSpec::path('\\Docs\\sub'));
		$this->assertSame('/', TimeSpec::path('/'));
		$this->assertSame('/', TimeSpec::path(''));
		$this->assertSame('/a/b', TimeSpec::path('./a//b/.'));
		try {
			TimeSpec::path('Docs/../../bob');
			$this->fail('accepted ..');
		} catch (\InvalidArgumentException) {
			$this->assertTrue(true);
		}
	}
}
