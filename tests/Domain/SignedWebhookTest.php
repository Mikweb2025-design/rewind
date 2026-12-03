<?php

declare(strict_types=1);

namespace OCA\Rewind\Tests\Domain;

use OCA\Rewind\Domain\SignedWebhook;
use OCA\Rewind\Tests\TestCase;

final class SignedWebhookTest extends TestCase {
	private const SECRET = 'whsec_test_123';
	private const BODY = '{"event":"incident.detected","incident":7}';

	public function testSignHeaders(): void {
		$h = SignedWebhook::sign(self::BODY, self::SECRET, 1700000000, 'incident.detected', '11111111-2222-4333-8444-555555555555');
		$this->assertSame('1700000000', $h['X-Rewind-Timestamp']);
		$this->assertSame('sha256=' . hash_hmac('sha256', '1700000000.' . self::BODY, self::SECRET), $h['X-Rewind-Signature']);
		$this->assertSame('incident.detected', $h['X-Rewind-Event']);
		$this->assertSame('11111111-2222-4333-8444-555555555555', $h['X-Rewind-Delivery']);
		$this->assertSame('application/json', $h['Content-Type']);
		$this->assertStringNotContainsString(self::SECRET, implode("\n", $h));
	}

	public function testGeneratedDeliveryIdIsUuidV4AndUnique(): void {
		$a = SignedWebhook::sign('x', self::SECRET, 1)['X-Rewind-Delivery'];
		$b = SignedWebhook::sign('x', self::SECRET, 1)['X-Rewind-Delivery'];
		$this->assertTrue(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a) === 1);
		$this->assertTrue($a !== $b);
	}

	public function testVerifyRoundTrip(): void {
		$h = SignedWebhook::sign(self::BODY, self::SECRET, 1700000000);
		$this->assertSame(['ok' => true], SignedWebhook::verify($h, self::BODY, self::SECRET, 300, 1700000100));
	}

	public function testVerifyIsCaseInsensitiveOnHeaderNames(): void {
		$h = array_change_key_case(SignedWebhook::sign(self::BODY, self::SECRET, 1700000000), CASE_LOWER);
		$this->assertTrue(SignedWebhook::verify($h, self::BODY, self::SECRET, 300, 1700000000)['ok']);
		$h['x-rewind-timestamp'] = ['1700000000'];
		$this->assertTrue(SignedWebhook::verify($h, self::BODY, self::SECRET, 300, 1700000000)['ok'], 'header arrays (PSR-7)');
	}

	public function testVerifyRejects(): void {
		$h = SignedWebhook::sign(self::BODY, self::SECRET, 1700000000);
		$now = 1700000010;
		$this->assertSame('signature_mismatch', SignedWebhook::verify($h, self::BODY . ' ', self::SECRET, 300, $now)['reason'], 'body changed');
		$this->assertSame('signature_mismatch', SignedWebhook::verify($h, self::BODY, 'other', 300, $now)['reason']);
		$t = $h;
		$t['X-Rewind-Timestamp'] = '1700000001';
		$this->assertSame('signature_mismatch', SignedWebhook::verify($t, self::BODY, self::SECRET, 300, $now)['reason'], 'timestamp is signed');
		$this->assertSame('timestamp_out_of_tolerance', SignedWebhook::verify($h, self::BODY, self::SECRET, 300, 1700000000 + 301)['reason'], 'replay');
		$this->assertSame('timestamp_out_of_tolerance', SignedWebhook::verify($h, self::BODY, self::SECRET, 300, 1700000000 - 301)['reason'], 'future');
		$this->assertTrue(SignedWebhook::verify($h, self::BODY, self::SECRET, 300, 1700000000 + 300)['ok'], 'boundary');
		$this->assertSame('missing_headers', SignedWebhook::verify([], self::BODY, self::SECRET)['reason']);
		$x = $h;
		$x['X-Rewind-Signature'] = 'sha1=abc';
		$this->assertSame('bad_signature_format', SignedWebhook::verify($x, self::BODY, self::SECRET, 300, $now)['reason']);
		$x = $h;
		$x['X-Rewind-Timestamp'] = '17e8';
		$this->assertSame('bad_timestamp', SignedWebhook::verify($x, self::BODY, self::SECRET, 300, $now)['reason']);
		$this->assertFalse(SignedWebhook::verify($h, self::BODY, '', 300, $now)['ok'], 'empty secret never matches');
	}

	public function testSecretRotation(): void {
		$h = SignedWebhook::sign(self::BODY, 'old', 1700000000);
		$this->assertTrue(SignedWebhook::verify($h, self::BODY, ['new', 'old'], 300, 1700000000)['ok']);
		$this->assertFalse(SignedWebhook::verify($h, self::BODY, ['new', 'newer'], 300, 1700000000)['ok']);
	}

	public function testKnownVectorMatchesOpenssl(): void {
		// documented in docs/dev/integrity-channels.md: printf '%s.%s' "$ts" "$body" | openssl dgst -sha256 -hmac "$secret"
		$h = SignedWebhook::sign('{"a":1}', 'secret', 1700000000);
		$this->assertSame('sha256=49f24e537407743fa4a0242bb63b94b9a47ee99cbbe071ccd8a22550ae411686', $h['X-Rewind-Signature'], 'computed independently with openssl');
	}

	public function testRetryScheduleBounds(): void {
		$base = [1 => 30, 2 => 60, 3 => 120, 4 => 240, 5 => 480];
		foreach ($base as $attempt => $b) {
			[$lo, $hi] = SignedWebhook::retryBounds($attempt);
			$this->assertSame((int)floor($b * 0.8), $lo);
			$this->assertSame((int)ceil($b * 1.2), $hi);
			for ($i = 0; $i < 50; $i++) {
				$d = SignedWebhook::retrySchedule($attempt);
				$this->assertTrue($d >= $lo && $d <= $hi, "attempt $attempt delay $d");
			}
		}
	}

	public function testRetryGivesUpAfterSixAttempts(): void {
		$this->assertNull(SignedWebhook::retrySchedule(6));
		$this->assertNull(SignedWebhook::retrySchedule(7));
		$this->assertNull(SignedWebhook::retryBounds(6));
		$n = 0;
		for ($a = 1; SignedWebhook::retrySchedule($a, 'x') !== null; $a++) {
			$n++;
		}
		$this->assertSame(5, $n, '6 attempts = the first try + 5 retries');
	}

	public function testRetryIsDeterministicWithSeed(): void {
		for ($a = 1; $a <= 5; $a++) {
			$this->assertSame(SignedWebhook::retrySchedule($a, 'delivery-1'), SignedWebhook::retrySchedule($a, 'delivery-1'));
		}
		$vals = [];
		foreach (range(1, 40) as $s) {
			$vals[SignedWebhook::retrySchedule(3, $s)] = true;
		}
		$this->assertTrue(count($vals) > 5, 'jitter actually spreads');
		$this->assertTrue(SignedWebhook::retrySchedule(0, 1) === SignedWebhook::retrySchedule(1, 1), 'attempt below 1 is clamped');
	}

	public function testPayloadNeverLeaksPathsOrContent(): void {
		$inc = ['id' => 7, 'uid' => 'alice', 'client' => 'Laptop-Anna', 'ua' => 'Mozilla/5.0 secret-ua', 'ip' => '203.0.113.9', 'started' => 1700000000, 'lastSeen' => 1700000300,
			'score' => 92, 'files' => 1234, 'reasons' => ['encrypted_content', 'ransom_names'], 'status' => 'frozen', 'opId' => null,
			'sample' => ['/Finance/Q4/Quarterly-report-final.xlsx', '/Private/Passwords.kdbx', '/Photos/IMG_0001.jpg', '/Secret/fourth.txt', '/x']];
		$p = SignedWebhook::payload($inc, 'incident.frozen');
		$j = json_encode($p, JSON_UNESCAPED_UNICODE);
		$this->assertSame('incident.frozen', $p['event']);
		$this->assertSame(1234, $p['files']);
		$this->assertSame(92, $p['score']);
		$this->assertCount(3, $p['sampleNames']);
		foreach (['/Finance', 'Q4', 'Quarterly-report-final', '/Private', 'Passwords', '203.0.113.9', 'Mozilla', 'secret-ua', 'fourth'] as $leak) {
			$this->assertStringNotContainsString($leak, $j, $leak);
		}
		$this->assertSame('Quar***.xlsx', $p['sampleNames'][0]);
		$this->assertSame('Pass***.kdbx', $p['sampleNames'][1]);
		$this->assertSame(['event', 'incident', 'user', 'device', 'status', 'score', 'files', 'started', 'lastSeen', 'reasons', 'sampleNames'], array_keys($p));
	}

	public function testPayloadAcceptsReportAndStructuredSamples(): void {
		$p = SignedWebhook::payload(['incident' => ['id' => 3, 'sample' => [['path' => '/a/b/secret-plan.docx', 'content' => 'TOP SECRET']], 'files' => 1], 'affected' => [['path' => '/leak/me.txt']]], 'incident.detected');
		$this->assertSame(3, $p['incident']);
		$this->assertSame(['secr***.docx'], $p['sampleNames']);
		$this->assertStringNotContainsString('TOP SECRET', json_encode($p));
		$this->assertStringNotContainsString('leak', json_encode($p));
	}

	public function testRedactName(): void {
		$this->assertSame('', SignedWebhook::redactName(''));
		$this->assertSame('b***', SignedWebhook::redactName('/a/b/'), 'trailing slash: the folder name');
		$this->assertSame('ab***', SignedWebhook::redactName('/x/ab'));
		$this->assertSame('Ärge***.txt', SignedWebhook::redactName('/Büro/Ärger.txt'));
		$this->assertTrue(mb_strlen(SignedWebhook::redactName('/' . str_repeat('x', 300) . '.verylongextension')) <= 24);
		$this->assertSame('abcd***', SignedWebhook::redactName("C:\\Users\\bob\\abcdefgh"));
		$this->assertSame('', SignedWebhook::redactName('..'));
	}

	public function testNtfy(): void {
		$n = SignedWebhook::ntfy('Rewind: alice frozen', 'Score 92, 1234 files', 5, ['warning', 'Skull!', '', 'lock']);
		$this->assertSame('Rewind: alice frozen', $n['headers']['Title']);
		$this->assertSame('5', $n['headers']['Priority']);
		$this->assertSame('warning,skull,lock', $n['headers']['Tags']);
		$this->assertSame('Score 92, 1234 files', $n['body']);
		$n = SignedWebhook::ntfy("Zürich\r\nX-Evil: 1", 'm', 99, []);
		$this->assertSame('5', $n['headers']['Priority'], 'clamped');
		$this->assertTrue(!isset($n['headers']['Tags']));
		$this->assertTrue(preg_match('/^=\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=$/', $n['headers']['Title']) === 1, 'non-ascii title is RFC 2047 encoded');
		$this->assertStringNotContainsString("\n", $n['headers']['Title']);
		$this->assertSame('1', SignedWebhook::ntfy('t', 'm', -4)['headers']['Priority']);
		$this->assertSame(['Title', 'Priority'], array_keys(SignedWebhook::ntfy('t', 'm', 3)['headers']), 'no auth or secret headers');
	}

	public function testValidateUrlAccepts(): void {
		foreach (['https://hooks.example.com/rewind', 'https://example.org:8443/a?b=c', 'https://1.1.1.1/x', 'https://[2606:4700:4700::1111]/x', 'https://sub.domain.example.co.uk'] as $u) {
			$this->assertTrue(SignedWebhook::validateUrl($u)['ok'], $u);
		}
	}

	public function testValidateUrlRejects(): void {
		$cases = [
			['http://example.com/x', 'scheme_not_allowed'], ['ftp://example.com', 'scheme_not_allowed'], ['file:///etc/passwd', 'invalid_url'], ['javascript:alert(1)', 'invalid_url'],
			['https://user:pw@example.com/', 'credentials_in_url'], ['https://user@example.com/', 'credentials_in_url'],
			['https://localhost/x', 'private_target'], ['https://LOCALHOST./x', 'private_target'], ['https://foo.localhost/', 'private_target'], ['https://nas.local/', 'private_target'], ['https://db.internal/', 'private_target'],
			['https://127.0.0.1/', 'private_target'], ['https://10.1.2.3/', 'private_target'], ['https://172.16.0.1/', 'private_target'], ['https://192.168.1.88/', 'private_target'],
			['https://169.254.169.254/latest/meta-data', 'private_target'], ['https://0.0.0.0/', 'private_target'], ['https://100.64.0.1/', 'private_target'],
			['https://[::1]/', 'private_target'], ['https://[fe80::1]/', 'private_target'], ['https://[fd00::1]/', 'private_target'], ['https://[::ffff:127.0.0.1]/', 'private_target'], ['https://[::ffff:192.168.0.5]/', 'private_target'],
			['https://2130706433/', 'private_target'], ['https://0x7f.0.0.1/', 'private_target'], ['https://0177.0.0.1/', 'private_target'],
			['', 'invalid_url'], ['https://', 'invalid_url'], ['https:///x', 'invalid_url'], ["https://exa mple.com", 'invalid_url'], ["https://example.com/\r\nHost: x", 'invalid_url'], ['https://example.com:99999/', 'invalid_url'],
			['https://example.com\\@evil.com/', 'invalid_url'],
		];
		foreach ($cases as [$u, $reason]) {
			$r = SignedWebhook::validateUrl($u);
			$this->assertFalse($r['ok'], $u);
			$this->assertSame($reason, $r['reason'], $u);
		}
	}

	public function testValidateUrlOptIns(): void {
		$this->assertTrue(SignedWebhook::validateUrl('http://example.com/x', true)['ok']);
		$this->assertFalse(SignedWebhook::validateUrl('http://127.0.0.1/x', true)['ok'], 'http opt-in does not open private targets');
		$this->assertTrue(SignedWebhook::validateUrl('https://192.168.1.50/x', false, true)['ok']);
		$this->assertTrue(SignedWebhook::validateUrl('http://nas.local:8080/h', true, true)['ok']);
		$this->assertFalse(SignedWebhook::validateUrl('https://u:p@192.168.1.50/x', true, true)['ok'], 'credentials never allowed');
		$this->assertFalse(SignedWebhook::validateUrl('file:///x', true, true)['ok']);
	}
}
