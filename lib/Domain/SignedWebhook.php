<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * Outgoing incident webhooks: HMAC signing and verification, retry schedule, privacy safe payload, ntfy push and
 * target URL validation. Pure functions; the HTTP call itself lives in the service layer.
 *
 * Signature = hex(HMAC-SHA256(secret, "<timestamp>.<raw body>")), sent as "sha256=<hex>". The timestamp is part of
 * the signed text so a captured request cannot be replayed outside the tolerance window.
 */
final class SignedWebhook {
	public const MAX_ATTEMPTS = 6;
	public const BASE_DELAY = 30;
	public const MAX_DELAY = 3600;
	public const JITTER = 0.2;
	public const SAMPLE_NAMES = 3;
	public const SAMPLE_NAME_LEN = 24;

	/**
	 * @return array<string,string> request headers
	 */
	public static function sign(string $body, string $secret, int $ts, string $event = 'incident.detected', ?string $deliveryId = null): array {
		if ($secret === '') {
			throw new \InvalidArgumentException('empty secret');
		}
		return [
			'Content-Type' => 'application/json',
			'User-Agent' => 'Rewind-Webhook/1',
			'X-Rewind-Timestamp' => (string)$ts,
			'X-Rewind-Signature' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, $secret),
			'X-Rewind-Event' => $event,
			'X-Rewind-Delivery' => $deliveryId ?? self::uuid(),
		];
	}

	/**
	 * Receiver side check.
	 * @param array<string,string|list<string>> $headers case insensitive
	 * @param string|list<string> $secret several secrets allow rotation (old + new)
	 * @return array{ok:bool,reason?:string}
	 */
	public static function verify(array $headers, string $body, string|array $secret, int $toleranceSeconds = 300, ?int $now = null): array {
		$h = [];
		foreach ($headers as $k => $v) {
			$h[strtolower((string)$k)] = is_array($v) ? (string)($v[0] ?? '') : (string)$v;
		}
		$ts = $h['x-rewind-timestamp'] ?? '';
		$sig = $h['x-rewind-signature'] ?? '';
		if ($ts === '' || $sig === '') {
			return ['ok' => false, 'reason' => 'missing_headers'];
		}
		if (preg_match('/^\d{1,12}$/', $ts) !== 1) {
			return ['ok' => false, 'reason' => 'bad_timestamp'];
		}
		if (!str_starts_with($sig, 'sha256=') || preg_match('/^[0-9a-f]{64}$/', substr($sig, 7)) !== 1) {
			return ['ok' => false, 'reason' => 'bad_signature_format'];
		}
		if (abs(($now ?? time()) - (int)$ts) > $toleranceSeconds) {
			return ['ok' => false, 'reason' => 'timestamp_out_of_tolerance'];
		}
		$match = false;
		foreach ((array)$secret as $s) {
			if ($s !== '' && hash_equals(hash_hmac('sha256', $ts . '.' . $body, (string)$s), substr($sig, 7))) {
				$match = true;
			}
		}
		return $match ? ['ok' => true] : ['ok' => false, 'reason' => 'signature_mismatch'];
	}

	/**
	 * Seconds to wait after failed attempt number $attempt (1 = first try failed) before the next one, null when
	 * the attempts are used up. 30s * 2^(n-1) capped at one hour, +-20% jitter. With a seed (e.g. the delivery id)
	 * the result is deterministic, so a job that is re-queued computes the same delay.
	 */
	public static function retrySchedule(int $attempt, int|string|null $seed = null): ?int {
		$attempt = max(1, $attempt);
		if ($attempt >= self::MAX_ATTEMPTS) {
			return null;
		}
		$base = min(self::MAX_DELAY, self::BASE_DELAY * (2 ** ($attempt - 1)));
		$frac = $seed === null ? random_int(0, 1000000) / 1000000 : hexdec(substr(hash('sha256', $seed . '|' . $attempt), 0, 8)) / 0xFFFFFFFF;
		return max(1, (int)round($base * (1 - self::JITTER + 2 * self::JITTER * $frac)));
	}

	/** inclusive bounds of retrySchedule() for tests and documentation */
	public static function retryBounds(int $attempt): ?array {
		$attempt = max(1, $attempt);
		if ($attempt >= self::MAX_ATTEMPTS) {
			return null;
		}
		$base = min(self::MAX_DELAY, self::BASE_DELAY * (2 ** ($attempt - 1)));
		return [(int)floor($base * (1 - self::JITTER)), (int)ceil($base * (1 + self::JITTER))];
	}

	/**
	 * Webhook body. Never contains file contents, paths, IPs or user agents: only counts, scores and a few
	 * redacted file names (name only, truncated, middle masked).
	 * @param array $incident IncidentService shape, or a ReportService report (uses its 'incident' key)
	 * @return array<string,mixed>
	 */
	public static function payload(array $incident, string $event): array {
		if (isset($incident['incident']) && is_array($incident['incident'])) {
			$incident = $incident['incident'];
		}
		$names = [];
		foreach (array_slice(array_values((array)($incident['sample'] ?? [])), 0, self::SAMPLE_NAMES) as $s) {
			$p = is_array($s) ? (string)($s['path'] ?? $s['name'] ?? '') : (string)$s;
			$n = self::redactName($p);
			if ($n !== '') {
				$names[] = $n;
			}
		}
		return [
			'event' => $event,
			'incident' => (int)($incident['id'] ?? 0),
			'user' => (string)($incident['uid'] ?? ''),
			'device' => mb_substr((string)($incident['client'] ?? ''), 0, 64),
			'status' => (string)($incident['status'] ?? ''),
			'score' => (int)($incident['score'] ?? 0),
			'files' => (int)($incident['files'] ?? 0),
			'started' => (int)($incident['started'] ?? 0),
			'lastSeen' => (int)($incident['lastSeen'] ?? 0),
			'reasons' => array_values(array_map('strval', array_slice((array)($incident['reasons'] ?? []), 0, 10))),
			'sampleNames' => $names,
		];
	}

	/** last path segment only, max 24 characters, middle replaced by "***": "Quarterly-report-final.xlsx" => "Quar***.xlsx" */
	public static function redactName(string $path): string {
		$name = basename(str_replace('\\', '/', $path));
		$name = (string)preg_replace('/[\x00-\x1f\x7f]/u', '', $name);
		if ($name === '' || $name === '.' || $name === '..') {
			return '';
		}
		$dot = mb_strrpos($name, '.');
		$ext = ($dot !== false && $dot > 0 && mb_strlen($name) - $dot <= 8) ? mb_substr($name, $dot) : '';
		$stem = $ext === '' ? $name : mb_substr($name, 0, $dot);
		$stem = mb_strlen($stem) > 4 ? mb_substr($stem, 0, 4) . '***' : mb_substr($stem, 0, 2) . '***';
		return mb_substr($stem . $ext, 0, self::SAMPLE_NAME_LEN);
	}

	/**
	 * ntfy style push (POST body = message, metadata in headers). No secrets in there; add the Authorization header
	 * for a protected topic in the service layer.
	 * @param list<string> $tags
	 * @return array{headers:array<string,string>,body:string}
	 */
	public static function ntfy(string $title, string $message, int $priority = 3, array $tags = []): array {
		$clean = array_values(array_filter(array_map(static fn ($t) => strtolower((string)preg_replace('/[^A-Za-z0-9_+\-]/', '', (string)$t)), $tags), static fn ($t) => $t !== ''));
		$title = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $title));
		$headers = [
			'Title' => preg_match('/^[\x20-\x7e]*$/', $title) === 1 ? $title : '=?UTF-8?B?' . base64_encode($title) . '?=',
			'Priority' => (string)max(1, min(5, $priority)),
		];
		if ($clean !== []) {
			$headers['Tags'] = implode(',', array_slice($clean, 0, 8));
		}
		return ['headers' => $headers, 'body' => $message];
	}

	/**
	 * @return array{ok:bool,reason?:string}
	 */
	public static function validateUrl(string $url, bool $allowHttp = false, bool $allowPrivate = false): array {
		if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
			return ['ok' => false, 'reason' => 'invalid_url'];
		}
		$p = parse_url($url);
		if ($p === false || !isset($p['scheme'], $p['host'])) {
			return ['ok' => false, 'reason' => 'invalid_url'];
		}
		$scheme = strtolower($p['scheme']);
		if ($scheme !== 'https' && !($allowHttp && $scheme === 'http')) {
			return ['ok' => false, 'reason' => 'scheme_not_allowed'];
		}
		if (isset($p['user']) || isset($p['pass'])) {
			return ['ok' => false, 'reason' => 'credentials_in_url'];
		}
		if (isset($p['port']) && ($p['port'] < 1 || $p['port'] > 65535)) {
			return ['ok' => false, 'reason' => 'invalid_url'];
		}
		$host = strtolower(rtrim($p['host'], '.'));
		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			$host = substr($host, 1, -1);
		}
		if ($host === '') {
			return ['ok' => false, 'reason' => 'invalid_url'];
		}
		if (!$allowPrivate) {
			if (self::isPrivateHost($host)) {
				return ['ok' => false, 'reason' => 'private_target'];
			}
		}
		return ['ok' => true];
	}

	/** true for private / loopback / link-local / reserved addresses and for names that point to the local network */
	public static function isPrivateHost(string $host): bool {
		if (in_array($host, ['localhost', 'ip6-localhost', 'ip6-loopback', 'broadcasthost'], true)) {
			return true;
		}
		foreach (['.localhost', '.local', '.localdomain', '.internal', '.lan', '.home', '.intranet', '.corp'] as $suffix) {
			if (str_ends_with($host, $suffix)) {
				return true;
			}
		}
		if (str_contains($host, ':')) {
			if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
				return true; // malformed literal: refuse
			}
			$bin = inet_pton($host);
			if ($bin !== false && substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
				return self::isPrivateHost(inet_ntop(substr($bin, 12)));
			}
			if ($bin !== false && $bin === str_repeat("\0", 16)) {
				return true;
			}
			return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
				|| (($bin[0] ?? '') === "\xfe" && ((ord($bin[1]) & 0xc0) === 0x80)); // fe80::/10 link-local
		}
		if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
			if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
				return true;
			}
			[$a, $b] = array_map('intval', explode('.', $host));
			return $a === 100 && $b >= 64 && $b <= 127; // CGNAT
		}
		// "2130706433", "0x7f.1", "0177.0.0.1": numeric spellings of an IPv4 address
		return preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+))*$/', $host) === 1;
	}

	public static function uuid(): string {
		$b = random_bytes(16);
		$b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
		$b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
		$h = bin2hex($b);
		return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
	}
}
