<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\HashChain;
use OCA\Rewind\Tests\TestCase;

final class HashChainTest extends TestCase {
	private const SECRET = 'test-secret-0123456789';

	/** @return list<array> */
	private function chain(int $n, ?array $legacy = null, int $startSeq = 1): array {
		$rows = [];
		foreach ($legacy ?? [] as $r) {
			$rows[] = ['seq' => 0, 'prev' => null, 'hash' => null, 'record' => $r];
		}
		$prev = null;
		for ($i = 0; $i < $n; $i++) {
			$rec = ['ts' => 1700000000 + $i, 'action' => 'write', 'path' => '/Docs/file' . $i . '.txt', 'flags' => $i % 2];
			$l = HashChain::link($prev, $rec, self::SECRET, $startSeq + $i);
			$rows[] = $l + ['record' => $rec];
			$prev = $l['hash'];
		}
		return $rows;
	}

	public function testLinkShape(): void {
		$l = HashChain::link(null, ['a' => 1], self::SECRET);
		$this->assertSame(['hash', 'prev', 'seq'], array_keys($l));
		$this->assertTrue(preg_match('/^[0-9a-f]{64}$/', $l['hash']) === 1);
		$this->assertNull($l['prev']);
		$this->assertSame(1, $l['seq']);
		$l2 = HashChain::link($l['hash'], ['a' => 1], self::SECRET, 2);
		$this->assertSame($l['hash'], $l2['prev']);
		$this->assertTrue($l['hash'] !== $l2['hash']);
		$this->assertSame($l['hash'], HashChain::link(null, ['a' => 1], self::SECRET)['hash'], 'deterministic');
		$this->assertTrue($l['hash'] !== HashChain::link(null, ['a' => 1], 'other')['hash'], 'secret matters');
	}

	public function testEmptySecretRejected(): void {
		try {
			HashChain::link(null, [], '');
			$this->fail('should throw');
		} catch (\InvalidArgumentException) {
			$this->assertTrue(true);
		}
	}

	public function testIntactChain(): void {
		$v = HashChain::verify($this->chain(20), self::SECRET);
		$this->assertTrue($v['ok']);
		$this->assertSame(20, $v['checked']);
		$this->assertNull($v['firstBroken']);
		$this->assertSame(0, $v['legacy']);
	}

	public function testAcceptsGenerators(): void {
		$rows = $this->chain(5);
		$gen = (function () use ($rows) {
			yield from $rows;
		})();
		$this->assertTrue(HashChain::verify($gen, self::SECRET)['ok']);
	}

	public function testWrongSecretFails(): void {
		$v = HashChain::verify($this->chain(3), 'nope');
		$this->assertFalse($v['ok']);
		$this->assertSame('hash_mismatch', $v['firstBroken']['reason']);
		$this->assertSame(1, $v['firstBroken']['seq']);
	}

	public function testDetectsModification(): void {
		$rows = $this->chain(10);
		$rows[4]['record']['path'] = '/Docs/innocent.txt';
		$v = HashChain::verify($rows, self::SECRET);
		$this->assertFalse($v['ok']);
		$this->assertSame(['seq' => 5, 'reason' => 'hash_mismatch'], $v['firstBroken']);
		$this->assertSame(4, $v['checked']);
	}

	public function testDetectsModificationOfLastRowAndFlags(): void {
		$rows = $this->chain(3);
		$rows[2]['record']['flags'] = 7;
		$this->assertSame(3, HashChain::verify($rows, self::SECRET)['firstBroken']['seq']);
	}

	public function testDetectsDeletionInTheMiddle(): void {
		$rows = $this->chain(10);
		unset($rows[5]);
		$v = HashChain::verify(array_values($rows), self::SECRET);
		$this->assertFalse($v['ok']);
		$this->assertSame(['seq' => 7, 'reason' => 'seq_gap'], $v['firstBroken']);
	}

	public function testDetectsDeletionEvenIfSeqIsRenumbered(): void {
		$rows = $this->chain(6);
		unset($rows[2]);
		$rows = array_values($rows);
		foreach ($rows as $i => &$r) {
			$r['seq'] = $i + 1;
		}
		unset($r);
		$v = HashChain::verify($rows, self::SECRET);
		$this->assertFalse($v['ok']);
		$this->assertSame(3, $v['firstBroken']['seq']);
		$this->assertTrue(in_array($v['firstBroken']['reason'], ['prev_mismatch', 'hash_mismatch'], true));
	}

	public function testDetectsReordering(): void {
		$rows = $this->chain(6);
		[$rows[2], $rows[3]] = [$rows[3], $rows[2]];
		$v = HashChain::verify($rows, self::SECRET);
		$this->assertFalse($v['ok']);
		$this->assertSame('seq_gap', $v['firstBroken']['reason']);
	}

	public function testDetectsInsertion(): void {
		$rows = $this->chain(6);
		$fake = ['seq' => 3, 'prev' => $rows[1]['hash'], 'hash' => str_repeat('a', 64), 'record' => ['ts' => 1, 'path' => '/evil']];
		array_splice($rows, 2, 0, [$fake]);
		$v = HashChain::verify($rows, self::SECRET);
		$this->assertFalse($v['ok']);
		$this->assertSame(['seq' => 3, 'reason' => 'hash_mismatch'], $v['firstBroken'], 'cannot forge the mac');
		// a duplicate seq is a gap too
		$rows = $this->chain(4);
		array_splice($rows, 2, 0, [$rows[1]]);
		$this->assertSame('seq_gap', HashChain::verify($rows, self::SECRET)['firstBroken']['reason']);
	}

	public function testDetectsRewrittenPrev(): void {
		$rows = $this->chain(4);
		$rows[2]['prev'] = str_repeat('0', 64);
		$this->assertSame(['seq' => 3, 'reason' => 'prev_mismatch'], HashChain::verify($rows, self::SECRET)['firstBroken']);
	}

	public function testStrippedHashInsideChainIsBroken(): void {
		$rows = $this->chain(4);
		$rows[2]['hash'] = null;
		$v = HashChain::verify($rows, self::SECRET);
		$this->assertFalse($v['ok'], 'downgrade to legacy row must not be accepted');
		$this->assertSame('hash_mismatch', $v['firstBroken']['reason']);
	}

	public function testTailTruncationNeedsAnchor(): void {
		$rows = $this->chain(10);
		$anchor = HashChain::anchor($rows[9]['hash'], 10, 1700000100);
		$cut = array_slice($rows, 0, 7);
		$this->assertTrue(HashChain::verify($cut, self::SECRET)['ok'], 'invisible without an anchor');
		$v = HashChain::verify($cut, self::SECRET, $anchor);
		$this->assertFalse($v['ok']);
		$this->assertSame(['seq' => 8, 'reason' => 'missing_anchor'], $v['firstBroken']);
		$this->assertTrue(HashChain::verify($rows, self::SECRET, $anchor)['ok']);
		$this->assertFalse(HashChain::verify([], self::SECRET, $anchor)['ok']);
	}

	public function testAnchorMidChainAndNewerRows(): void {
		$rows = $this->chain(10);
		$anchor = HashChain::anchor($rows[4]['hash'], 5, 1);
		$this->assertTrue(HashChain::verify($rows, self::SECRET, $anchor)['ok'], 'rows appended after the anchor are fine');
		$bad = HashChain::anchor(str_repeat('b', 64), 5, 1);
		$this->assertSame('missing_anchor', HashChain::verify($rows, self::SECRET, $bad)['firstBroken']['reason'], 'replaced history');
	}

	public function testAnchorOlderThanRetainedHistoryIsSkipped(): void {
		$rows = array_slice($this->chain(10), 5); // journal purge removed seq 1..5
		$anchor = HashChain::anchor(str_repeat('c', 64), 3, 1);
		$v = HashChain::verify($rows, self::SECRET, $anchor);
		$this->assertTrue($v['ok']);
		$this->assertSame(5, $v['checked']);
	}

	public function testMalformedAnchorFails(): void {
		$this->assertSame('missing_anchor', HashChain::verify($this->chain(2), self::SECRET, 'garbage')['firstBroken']['reason']);
	}

	public function testLegacyRowsAreCountedAndSkipped(): void {
		$rows = $this->chain(5, [['ts' => 1, 'path' => '/old1'], ['ts' => 2, 'path' => '/old2'], ['ts' => 3, 'path' => '/old3']]);
		$v = HashChain::verify($rows, self::SECRET);
		$this->assertTrue($v['ok']);
		$this->assertSame(3, $v['legacy']);
		$this->assertSame(5, $v['checked']);
		$v = HashChain::verify([['seq' => 0, 'record' => ['x' => 1]]], self::SECRET);
		$this->assertTrue($v['ok']);
		$this->assertSame(1, $v['legacy']);
		$this->assertSame(0, $v['checked']);
		$rows = $this->chain(5, [['ts' => 1]]);
		$rows[3]['record']['ts'] = 5;
		$this->assertFalse(HashChain::verify($rows, self::SECRET)['ok']);
	}

	public function testChainMayStartAnywhere(): void {
		$rows = array_slice($this->chain(8), 3);
		$v = HashChain::verify($rows, self::SECRET);
		$this->assertTrue($v['ok'], 'old rows purged by retention');
		$this->assertSame(5, $v['checked']);
	}

	public function testAnchorRoundTrip(): void {
		$h = hash('sha256', 'x');
		$a = HashChain::anchor($h, 42, 1700000000);
		$this->assertSame('rwa1:42:1700000000:' . $h, $a);
		$this->assertSame(['seq' => 42, 'time' => 1700000000, 'hash' => $h], HashChain::parseAnchor($a));
		$this->assertNull(HashChain::parseAnchor('rwa1:42:1700000000:XYZ'));
		$this->assertNull(HashChain::parseAnchor('rwa2:42:1:' . $h));
		$this->assertNull(HashChain::parseAnchor($a . "\n"));
		$this->assertNull(HashChain::parseAnchor(''));
	}

	// ---- canonical encoding ----

	public function testCanonicalKeyOrderAndWhitespace(): void {
		$this->assertSame('{"a":1,"b":{"x":[1,2,{"p":true,"q":null}],"y":"z"}}', HashChain::canonicalJson(['b' => ['y' => 'z', 'x' => [1, 2, ['q' => null, 'p' => true]]], 'a' => 1]));
		$this->assertSame(HashChain::canonicalJson(['a' => 1, 'b' => 2]), HashChain::canonicalJson(['b' => 2, 'a' => 1]));
		$this->assertSame('[3,1,2]', HashChain::canonicalJson([3, 1, 2]), 'lists keep order');
		$this->assertSame('[]', HashChain::canonicalJson([]));
		$this->assertSame('{"B":1,"a":2,"é":3}', HashChain::canonicalJson(['é' => 3, 'a' => 2, 'B' => 1]), 'bytewise sort, uppercase first');
	}

	public function testCanonicalUnicodeAndEscapes(): void {
		$this->assertSame('"Zürich 日本 😀"', HashChain::canonicalJson('Zürich 日本 😀'), 'raw utf-8, no \\u escapes, no slash escaping');
		$this->assertSame('"a/b"', HashChain::canonicalJson('a/b'));
		$this->assertSame('"q\\"b\\\\n\\u000a\\u0009\\u0000"', HashChain::canonicalJson("q\"b\\n\n\t\0"));
		$this->assertSame('"' . "\x7f" . '"', HashChain::canonicalJson("\x7f"));
		$bad = "name\xff\xfe.txt";
		$this->assertSame('"!b64:' . base64_encode($bad) . '"', HashChain::canonicalJson($bad), 'invalid utf-8 is lossless and deterministic');
		$this->assertTrue(HashChain::canonicalJson("e\u{0301}") !== HashChain::canonicalJson("\u{00e9}"), 'no unicode normalisation (platform independent)');
	}

	public function testCanonicalNumbers(): void {
		$this->assertSame('5', HashChain::canonicalJson(5));
		$this->assertSame('5', HashChain::canonicalJson(5.0));
		$this->assertSame('0', HashChain::canonicalJson(-0.0));
		$this->assertSame('-3', HashChain::canonicalJson(-3.0));
		$this->assertSame('1e-1', HashChain::canonicalJson(0.1));
		$this->assertSame('1.5e0', HashChain::canonicalJson(1.5));
		$this->assertSame('-2.5e-7', HashChain::canonicalJson(-0.00000025));
		$this->assertSame('1.5e22', HashChain::canonicalJson(1.5e22));
		$this->assertSame('1e15', HashChain::canonicalJson(1e15));
		$this->assertSame('3.141592653589793e0', HashChain::canonicalJson(M_PI));
		$this->assertSame('9007199254740993', HashChain::canonicalJson(9007199254740993));
		$this->assertSame('5', HashChain::canonicalJson('5'), 'db drivers return numeric strings');
		$this->assertSame('-12', HashChain::canonicalJson('-12'));
		$this->assertSame('"007"', HashChain::canonicalJson('007'), 'leading zeros stay a string');
		$this->assertSame('"-0"', HashChain::canonicalJson('-0'));
		$this->assertSame('"1.5"', HashChain::canonicalJson('1.5'));
		$this->assertSame('"5"', HashChain::canonicalJson('5', false));
		foreach ([NAN, INF, -INF] as $bad) {
			try {
				HashChain::canonicalJson($bad);
				$this->fail('should throw');
			} catch (\InvalidArgumentException) {
				$this->assertTrue(true);
			}
		}
	}

	public function testFloatShortestRoundTripIsIniIndependent(): void {
		$old = ini_get('serialize_precision');
		foreach (['-1', '17', '5'] as $p) {
			ini_set('serialize_precision', $p);
			$this->assertSame('1e-1', HashChain::canonicalJson(0.1));
			$this->assertSame('2.2250738585072014e-308', HashChain::canonicalJson(2.2250738585072014E-308));
		}
		ini_set('serialize_precision', (string)$old);
	}

	public function testCanonicalFloatsRoundTrip(): void {
		foreach ([0.1, 0.2 + 0.1, 1 / 3, 123456.789, 1e-10, 5e-324, 1.7976931348623157e308, 99.99, 0.5] as $f) {
			$c = HashChain::canonicalJson($f);
			$this->assertSame($f, (float)$c, $c);
		}
	}

	public function testNestedArraysAndTypeStability(): void {
		$a = ['ts' => 5, 'paths' => ['/a', '/b'], 'meta' => ['size' => '10', 'ratio' => 0.25, 'tags' => []]];
		$b = ['meta' => ['tags' => [], 'ratio' => 0.25, 'size' => 10], 'paths' => ['/a', '/b'], 'ts' => '5'];
		$this->assertSame(HashChain::canonicalJson($a), HashChain::canonicalJson($b), 'row from the database == record at insert time');
		$this->assertSame(HashChain::link(null, $a, self::SECRET)['hash'], HashChain::link(null, $b, self::SECRET)['hash']);
		$this->assertTrue(HashChain::canonicalJson($a) !== HashChain::canonicalJson(['ts' => 5, 'paths' => ['/b', '/a']] + $a), 'list order is significant');
	}

	public function testKnownVector(): void {
		// pins the on-disk format: if this changes, every stored chain would break
		$rec = ['ts' => 1700000000, 'action' => 'rename', 'path' => '/Büro/Ärger 😀.docx', 'old_path' => null, 'flags' => 3, 'ratio' => 0.75];
		$this->assertSame('{"prev":null,"record":{"action":"rename","flags":3,"old_path":null,"path":"/Büro/Ärger 😀.docx","ratio":7.5e-1,"ts":1700000000},"seq":1}',
			HashChain::canonicalJson(['seq' => 1, 'record' => $rec, 'prev' => null]));
		$this->assertSame('b3c20ed4386e81c873cb98f1a56bacecb461c331ddf17bbb1bdd6b634eba0e83', HashChain::link(null, $rec, 'vector-secret')['hash']);
	}

	public function testDepthLimit(): void {
		$a = [];
		for ($i = 0; $i < 70; $i++) {
			$a = [$a];
		}
		try {
			HashChain::canonicalJson($a);
			$this->fail('should throw');
		} catch (\InvalidArgumentException) {
			$this->assertTrue(true);
		}
	}
}
