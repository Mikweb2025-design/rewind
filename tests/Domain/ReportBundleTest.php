<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\HashChain;
use OCA\Rewind\Domain\ReportBundle;
use OCA\Rewind\Tests\TestCase;

final class ReportBundleTest extends TestCase {
	private function report(): array {
		return [
			'incident' => ['id' => 7, 'uid' => 'alice', 'client' => 'Laptop <script>alert(1)</script>', 'status' => 'rewound', 'score' => 92, 'started' => 1700000000, 'lastSeen' => 1700000300, 'reasons' => ['encrypted_content', 'ransom_names'], 'opId' => 3],
			'generated' => 1700001000,
			'operation' => ['id' => 3, 'created' => 1700000500, 'status' => 'done', 'counts' => ['restored' => 40, 'deleted' => 2]],
			'freezes' => [['started' => 1700000120, 'ended' => null, 'client' => null], ['started' => 1700000130, 'ended' => 1700000900, 'client' => 'Laptop']],
			'moments' => [['ts' => 1700000000, 'what' => 'first_change'], ['ts' => 1700000500, 'what' => 'rewound', 'n' => 42]],
			'timeline' => [['ts' => 1700000000, 'total' => 5, 'flagged' => 2], ['ts' => 1700000060, 'total' => 20, 'flagged' => 18], ['ts' => 1700000120, 'total' => 0, 'flagged' => 0]],
			'affected' => [['path' => '/Docs/"><img src=x onerror=alert(1)>.docx.locked', 'action' => 'rename', 'ts' => 1700000100, 'signals' => ['ransom_names'], 'old_path' => '/Docs/a.docx'], ['path' => '/Büro/Ärger 😀.pdf', 'action' => 'write', 'ts' => 1700000090, 'signals' => [], 'old_path' => null]],
			'affectedTotal' => 2, 'decoysHit' => 1,
			'stats' => ['events' => 25, 'flagged' => 20, 'byAction' => ['write' => 20, 'rename' => 5], 'timeToContain' => 120, 'duration' => 300],
		];
	}

	private function proof(bool $ok = true): array {
		$secret = 'k';
		$rows = [];
		$links = [];
		$prev = null;
		for ($i = 1; $i <= 4; $i++) {
			$rec = ['ts' => 1700000000 + $i, 'path' => '/f' . $i];
			$l = HashChain::link($prev, $rec, $secret, $i);
			$rows[] = $l + ['record' => $rec];
			$links[] = $l;
			$prev = $l['hash'];
		}
		return ['links' => $links, 'anchor' => HashChain::anchor($prev, 4, 1700000999), 'verdict' => $ok ? HashChain::verify($rows, $secret) : ['ok' => false, 'checked' => 2, 'legacy' => 0, 'firstBroken' => ['seq' => 3, 'reason' => 'hash_mismatch']]];
	}

	private function bundle(?string $seal = null): array {
		return ReportBundle::build($this->report(), $this->proof(), ['generated' => 1700001000, 'version' => '0.4.0', 'instance' => 'cloud.example.com', 'generatedBy' => 'admin'], $seal);
	}

	public function testBuildShape(): void {
		$b = $this->bundle();
		$this->assertSame(['json', 'html', 'sha256'], array_keys($b));
		$this->assertTrue(preg_match('/^[0-9a-f]{64}$/', $b['sha256']) === 1);
		$d = json_decode($b['json'], true);
		$this->assertSame('rewind-forensic-bundle', $d['format']);
		$this->assertSame($b['sha256'], $d['manifest']['bundle']);
		$this->assertSame(['chain', 'meta', 'report'], array_keys($d['manifest']['sections']), 'canonical order');
		$this->assertCount(4, $d['chain']['links']);
		$this->assertTrue($d['chain']['anchor'] !== null);
		$this->assertSame($this->report()['incident']['client'], $d['report']['incident']['client'], 'lossless');
	}

	public function testDeterministic(): void {
		$a = $this->bundle();
		$b = $this->bundle();
		$this->assertSame($a['json'], $b['json']);
		$this->assertSame($a['sha256'], $b['sha256']);
		$this->assertSame($a['html'], $b['html']);
		$r = $this->report();
		$r2 = array_reverse($r, true);
		$this->assertSame($a['sha256'], ReportBundle::build($r2, $this->proof(), ['generated' => 1700001000, 'version' => '0.4.0', 'instance' => 'cloud.example.com', 'generatedBy' => 'admin'])['sha256'], 'key order does not matter');
	}

	public function testVerifyAcceptsOwnOutput(): void {
		$this->assertSame(['ok' => true], ReportBundle::verify($this->bundle()['json']));
	}

	public function testVerifyDetectsTampering(): void {
		$b = $this->bundle();
		$d = json_decode($b['json'], true);
		$d['report']['affectedTotal'] = 0;
		$r = ReportBundle::verify(json_encode($d));
		$this->assertFalse($r['ok']);
		$this->assertSame('section_mismatch:report', $r['reason']);
		$d = json_decode($b['json'], true);
		$d['chain']['verdict']['ok'] = false;
		$this->assertSame('section_mismatch:chain', ReportBundle::verify(json_encode($d))['reason']);
		$d = json_decode($b['json'], true);
		$d['meta']['generatedBy'] = 'mallory';
		$this->assertSame('section_mismatch:meta', ReportBundle::verify(json_encode($d))['reason']);
	}

	public function testVerifyDetectsManifestRewrite(): void {
		$d = json_decode($this->bundle()['json'], true);
		$d['report']['stats']['events'] = 1;
		$d['manifest']['sections']['report'] = hash('sha256', HashChain::canonicalJson($d['report'], false));
		$this->assertSame('bundle_mismatch', ReportBundle::verify(json_encode($d))['reason'], 'attacker fixed the section hash but not the bundle hash');
	}

	public function testVerifyIsWhitespaceInsensitive(): void {
		$d = json_decode($this->bundle()['json'], true);
		$this->assertTrue(ReportBundle::verify(json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))['ok'], 'pretty printed copy still verifies');
		$this->assertTrue(ReportBundle::verify(json_encode($d))['ok'], 'escaped unicode too');
	}

	public function testVerifyRejectsGarbage(): void {
		$this->assertSame('invalid_json', ReportBundle::verify('{nope')['reason']);
		$this->assertSame('bad_format', ReportBundle::verify('{}')['reason']);
		$this->assertSame('bad_format', ReportBundle::verify('[]')['reason']);
		$this->assertSame('bad_format', ReportBundle::verify('"x"')['reason']);
		$d = json_decode($this->bundle()['json'], true);
		unset($d['chain']);
		$this->assertSame('bad_format', ReportBundle::verify(json_encode($d))['reason']);
		$d = json_decode($this->bundle()['json'], true);
		$d['version'] = 99;
		$this->assertSame('bad_format', ReportBundle::verify(json_encode($d))['reason']);
	}

	public function testVerifyChecksChainConsistency(): void {
		$p = $this->proof();
		unset($p['links'][1]);
		$b = ReportBundle::build($this->report(), $p, ['generated' => 1]);
		$this->assertSame('chain_inconsistent', ReportBundle::verify($b['json'])['reason'], 'gap in the exported links');
		$p = $this->proof();
		$p['anchor'] = HashChain::anchor(str_repeat('0', 64), 4, 1);
		$this->assertSame('chain_inconsistent', ReportBundle::verify(ReportBundle::build($this->report(), $p, [])['json'])['reason'], 'anchor contradicts the last link');
		$p = $this->proof();
		$p['links'][2]['prev'] = str_repeat('f', 64);
		$this->assertSame('chain_inconsistent', ReportBundle::verify(ReportBundle::build($this->report(), $p, [])['json'])['reason']);
	}

	public function testSeal(): void {
		$b = $this->bundle('seal-secret');
		$this->assertTrue(ReportBundle::verify($b['json'], 'seal-secret')['ok']);
		$this->assertSame('seal_mismatch', ReportBundle::verify($b['json'], 'wrong')['reason']);
		$this->assertSame('seal_mismatch', ReportBundle::verify($this->bundle()['json'], 'seal-secret')['reason'], 'unsealed bundle with a secret supplied');
		$this->assertTrue(ReportBundle::verify($b['json'])['ok'], 'hash check works without the secret');
		$this->assertStringContainsString('Instance seal', $b['html']);
		$this->assertStringNotContainsString('seal-secret', $b['json'] . $b['html']);
	}

	public function testHtmlIsStandaloneAndPrintReady(): void {
		$h = $this->bundle()['html'];
		$this->assertTrue(str_starts_with($h, '<!doctype html>'));
		$this->assertStringContainsString('@page{size:A4', $h);
		$this->assertStringContainsString('<style>', $h);
		$this->assertTrue(preg_match('/<(script|link|iframe|object|embed)\b/i', $h) !== 1, 'no scripts or external resources');
		$this->assertTrue(preg_match('/(src|href)\s*=\s*["\']?(https?:)?\/\//i', $h) !== 1, 'no external assets');
		$this->assertTrue(preg_match('/url\(\s*["\']?(?!data:)/i', $h) !== 1, 'no css url()');
		$this->assertStringContainsString("default-src 'none'", $h);
		foreach (['Integrity verdict', 'Timeline', 'Affected files', 'Signature block', 'Recovery'] as $s) {
			$this->assertStringContainsString($s, $h, $s);
		}
		$this->assertStringContainsString('<svg', $h);
	}

	public function testHtmlContainsFactsAndBundleHash(): void {
		$b = $this->bundle();
		$this->assertStringContainsString($b['sha256'], $b['html'], 'signature block quotes the bundle hash');
		$this->assertStringContainsString('Incident report #7', $b['html']);
		$this->assertStringContainsString('2023-11-14 22:13:20 UTC', $b['html']);
		$this->assertStringContainsString('Intact: 4 journal records verified', $b['html']);
		$this->assertStringContainsString('rwa1:4:1700000999:', $b['html']);
		$this->assertStringContainsString('Büro/Ärger 😀.pdf', $b['html'], 'utf-8 kept');
		$this->assertStringContainsString('first_change', $b['html']);
		$this->assertStringContainsString('whole account', $b['html']);
	}

	public function testHtmlEscapesEverything(): void {
		$h = $this->bundle()['html'];
		$this->assertStringNotContainsString('<script>alert(1)', $h);
		$this->assertStringNotContainsString('<img src=x', $h);
		$this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $h);
		$this->assertStringContainsString('&quot;&gt;&lt;img src=x onerror=alert(1)&gt;', $h);
		$r = $this->report();
		$r['incident']['uid'] = "a'b\"c<d>&e";
		$r['moments'][] = ['ts' => 1, 'what' => '<b>x</b>'];
		$r['stats']['timeToContain'] = '<i>';
		$h2 = ReportBundle::build($r, $this->proof(), ['generatedBy' => '<u>me</u>', 'version' => '"><svg onload=1>', 'instance' => '<x>'])['html'];
		$this->assertStringNotContainsString('<b>x</b>', $h2);
		$this->assertStringNotContainsString('<u>me</u>', $h2);
		$this->assertStringNotContainsString('<svg onload', $h2);
		$this->assertStringNotContainsString('<i> s', $h2);
		$this->assertStringContainsString('a&apos;b&quot;c&lt;d&gt;&amp;e', $h2);
	}

	public function testVerdictVariants(): void {
		$bad = ReportBundle::build($this->report(), $this->proof(false), [])['html'];
		$this->assertStringContainsString('TAMPERING DETECTED at record #3: hash_mismatch', $bad);
		$this->assertStringContainsString('class="verdict bad"', $bad);
		$none = ReportBundle::build($this->report(), ['links' => []], [])['html'];
		$this->assertStringContainsString('Not verified', $none);
		$this->assertStringContainsString('No anchor', $none);
		$this->assertSame(['ok' => true], ReportBundle::verify(ReportBundle::build($this->report(), ['links' => []], [])['json']));
	}

	public function testMinimalAndEmptyReportsDoNotCrash(): void {
		$b = ReportBundle::build([], [], []);
		$this->assertTrue(ReportBundle::verify($b['json'])['ok']);
		$this->assertStringContainsString('Signature block', $b['html']);
		$b = ReportBundle::build(['incident' => ['id' => 1], 'timeline' => [], 'affected' => []], ['links' => []], ['generated' => 5]);
		$this->assertTrue(ReportBundle::verify($b['json'])['ok']);
	}

	public function testLargeAffectedListIsCappedInHtmlButFullInJson(): void {
		$r = $this->report();
		$r['affected'] = [];
		for ($i = 0; $i < 500; $i++) {
			$r['affected'][] = ['path' => '/f/' . $i . '.txt', 'action' => 'write', 'ts' => 1700000000, 'signals' => [], 'old_path' => null];
		}
		$r['affectedTotal'] = 500;
		$b = ReportBundle::build($r, $this->proof(), []);
		$this->assertSame(500, count(json_decode($b['json'], true)['report']['affected']));
		$this->assertSame(200, substr_count($b['html'], '.txt'));
		$this->assertStringContainsString('500 files touched, 200 listed', $b['html']);
	}

	public function testChainVerdictFromRealVerify(): void {
		$p = $this->proof();
		$this->assertTrue($p['verdict']['ok']);
		$d = json_decode(ReportBundle::build($this->report(), $p, [])['json'], true);
		$this->assertSame(4, $d['chain']['verdict']['checked']);
		$this->assertNull($d['chain']['verdict']['firstBroken']);
	}
}
