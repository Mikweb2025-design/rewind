<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\LineDiff;
use OCA\Rewind\Tests\TestCase;

final class LineDiffTest extends TestCase {
	private function render(array $ops): string {
		return implode('', array_map(fn ($o) => $o[0] . $o[1] . "\n", $ops));
	}

	public function testLinesNormaliseNewlines(): void {
		$this->assertSame(['a', 'b', ''], LineDiff::lines("a\r\nb\r\n\n"));
		$this->assertSame([], LineDiff::lines(''));
		$this->assertSame(['x'], LineDiff::lines('x'));
	}

	public function testIdenticalIsAllEqual(): void {
		$ops = LineDiff::diff(['a', 'b'], ['a', 'b']);
		$this->assertSame("=a\n=b\n", $this->render($ops));
		$h = LineDiff::hunks($ops);
		$this->assertCount(0, $h['hunks']);
		$this->assertSame(2, $h['same']);
	}

	public function testChangedLineInTheMiddle(): void {
		$ops = LineDiff::diff(['a', 'b', 'c'], ['a', 'B', 'c']);
		$this->assertSame("=a\n-b\n+B\n=c\n", $this->render($ops));
	}

	public function testInsertAndDeleteKeepTheCommonLines(): void {
		$ops = LineDiff::diff(['one', 'two', 'three', 'four'], ['zero', 'one', 'three', 'four', 'five']);
		$this->assertSame("+zero\n=one\n-two\n=three\n=four\n+five\n", $this->render($ops));
	}

	public function testEmptySides(): void {
		$this->assertSame("+a\n+b\n", $this->render(LineDiff::diff([], ['a', 'b'])));
		$this->assertSame("-a\n", $this->render(LineDiff::diff(['a'], [])));
	}

	public function testHunksHaveContextAndLineNumbers(): void {
		$a = array_map(fn ($i) => "line $i", range(1, 30));
		$b = $a;
		$b[14] = 'changed';
		$h = LineDiff::hunks(LineDiff::diff($a, $b), 2);
		$this->assertCount(1, $h['hunks']);
		$rows = $h['hunks'][0]['rows'];
		$this->assertCount(6, $rows);
		$this->assertSame(['t' => '=', 'a' => 13, 'b' => 13, 'text' => 'line 13'], $rows[0]);
		$this->assertSame('-', $rows[2]['t']);
		$this->assertSame(15, $rows[2]['a']);
		$this->assertNull($rows[2]['b']);
		$this->assertSame('+', $rows[3]['t']);
		$this->assertSame(15, $rows[3]['b']);
		$this->assertSame(1, $h['added']);
		$this->assertSame(1, $h['removed']);
	}

	public function testDistantChangesMakeTwoHunks(): void {
		$a = array_map(fn ($i) => "l$i", range(1, 40));
		$b = $a;
		$b[2] = 'x';
		$b[35] = 'y';
		$this->assertCount(2, LineDiff::hunks(LineDiff::diff($a, $b), 3)['hunks']);
	}

	public function testHugeInputsFallBackToReplaceAndAreCapped(): void {
		$a = array_map(fn ($i) => "a$i", range(1, 2500));
		$b = array_map(fn ($i) => "b$i", range(1, 2500));
		$ops = LineDiff::diff($a, $b);
		$this->assertCount(5000, $ops);
		$h = LineDiff::hunks($ops, 3, 100);
		$this->assertTrue($h['truncated']);
		$this->assertSame(100, array_sum(array_map(fn ($x) => count($x['rows']), $h['hunks'])));
	}

	public function testLongLinesAreShortened(): void {
		$h = LineDiff::hunks([['+', str_repeat('z', 1000)]], 3, 600, 50);
		$this->assertSame(51, mb_strlen($h['hunks'][0]['rows'][0]['text']));
	}
}
