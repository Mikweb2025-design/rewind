# Integrity and alert channels (domain API)

Three pure-PHP classes in `lib/Domain` (no Nextcloud dependencies, tests in `tests/Domain`):

| Class | Purpose |
|---|---|
| `HashChain` | Tamper evident append-only chain for journal / incident rows (HMAC-SHA256) |
| `SignedWebhook` | Signed outgoing webhooks, retry schedule, privacy-safe payload, ntfy push, URL validation |
| `ReportBundle` | Forensic export of an incident report: canonical JSON + SHA-256 manifest + printable HTML |

All of them are side-effect free: the caller does the DB, HTTP and clock work.

## HashChain

```php
HashChain::link(?string $prevHash, array $record, string $secret, int $seq = 1): array{hash,prev,seq}
HashChain::verify(iterable $rows, string $secret, ?string $anchor = null): array{ok,checked,firstBroken,legacy}
HashChain::anchor(string $lastHash, int $seq, int $time): string
HashChain::parseAnchor(string $anchor): ?array{seq,time,hash}
HashChain::canonicalJson(mixed $v, bool $normalize = true): string
```

`hash = HMAC-SHA256(secret, canonicalJson({prev, record, seq}))`. `seq` starts at 1 and grows by exactly 1.
`prev` is the previous row's hash (`null` for the first link).

Rows handed to `verify()` (ascending `seq`; a generator is fine, so stream the table):

```php
['seq' => 17, 'prev' => '<64 hex>', 'hash' => '<64 hex>', 'record' => ['ts' => 1700000000, 'action' => 'write', 'path' => '/Docs/a.txt', 'flags' => 1]]
```

Result:

```php
['ok' => false, 'checked' => 16, 'firstBroken' => ['seq' => 17, 'reason' => 'hash_mismatch'], 'legacy' => 120]
```

| reason | meaning |
|---|---|
| `hash_mismatch` | record, prev or seq was edited, a hash was stripped from a chained row, or wrong secret |
| `prev_mismatch` | the row does not point to the hash of the row before it |
| `seq_gap` | rows deleted, duplicated or reordered |
| `missing_anchor` | chain ends before the anchor (tail truncated) or the anchored row differs, or the anchor string is malformed |

Rules:

- Rows without a hash are **legacy** (created before 0.4.0): counted in `legacy` and skipped. The chain starts at the
  first hashed row. A hash-less row *after* the chain started is treated as tampering (downgrade).
- The first hashed row may have any `prev`/`seq` (retention purge removes old rows); the chain is checked from there.
- An anchor older than the oldest retained row is not checkable and is ignored.
- Tail truncation is undetectable without an anchor. The anchor is only as trustworthy as where it is stored.

### Canonical encoding (Rewind canonical JSON v1)

The format is pinned by tests (`testKnownVector`); changing it invalidates every stored chain.

- object keys sorted bytewise (`strcmp`), lists keep their order, no whitespace
- strings: raw UTF-8, only `"`, `\` and U+0000..U+001F escaped (`\u00xx` lowercase), `/` not escaped, no Unicode normalisation
- invalid UTF-8 becomes the string `!b64:<base64>` (lossless, deterministic)
- integers decimal; integral floats (and `-0.0`) become integers; other floats the shortest round-trip form
  `<mantissa>e<exp>` (`0.1` = `1e-1`, `1.5` = `1.5e0`), independent of `serialize_precision` and locale; NaN/INF throw
- with `$normalize = true` (default, used for chain records) integer-like strings (`"5"`, `"-12"`, not `"007"`) are
  hashed as integers, so a DB driver returning `"5"` instead of `5` does not break verification. Cast to `int`
  anyway when you build the record.
- max depth 64. Objects/arrays only: no PHP objects in a record.

Pitfall: an object whose keys are exactly `0..n-1` is a list for PHP and encodes as a list. Do not use such maps in records.

## SignedWebhook

```php
SignedWebhook::sign(string $body, string $secret, int $ts, string $event = 'incident.detected', ?string $deliveryId = null): array<string,string>
SignedWebhook::verify(array $headers, string $body, string|array $secret, int $toleranceSeconds = 300, ?int $now = null): array{ok,reason?}
SignedWebhook::retrySchedule(int $attempt, int|string|null $seed = null): ?int
SignedWebhook::retryBounds(int $attempt): ?array{int,int}
SignedWebhook::payload(array $incident, string $event): array
SignedWebhook::ntfy(string $title, string $message, int $priority = 3, array $tags = []): array{headers,body}
SignedWebhook::validateUrl(string $url, bool $allowHttp = false, bool $allowPrivate = false): array{ok,reason?}
SignedWebhook::isPrivateHost(string $host): bool
```

### Request

```
POST /hook HTTP/1.1
Content-Type: application/json
User-Agent: Rewind-Webhook/1
X-Rewind-Timestamp: 1700000000
X-Rewind-Signature: sha256=<hex hmac-sha256(secret, "<timestamp>.<raw body>")>
X-Rewind-Event: incident.detected
X-Rewind-Delivery: 3f0a2b1c-7d5e-4a98-b1c2-0d9e8f7a6b5c

{"event":"incident.detected","incident":7,"user":"alice","device":"Laptop-Anna","status":"frozen","score":92,"files":1234,"started":1700000000,"lastSeen":1700000300,"reasons":["encrypted_content","ransom_names"],"sampleNames":["Quar***.xlsx","Pass***.kdbx","IMG_***.jpg"]}
```

Events (convention): `incident.detected`, `incident.frozen`, `incident.rewound`, `webhook.test`.
`X-Rewind-Delivery` is a UUID v4, identical on every retry of the same delivery: receivers dedupe on it.

### Payload privacy

`payload()` never contains file contents, full paths, IPs, user agents or the secret. It carries counts, the score, the
device name and at most 3 sample names: last path segment only, stem cut to 4 characters + `***`, extension kept,
max 24 characters. Accepts an `IncidentService` row or a `ReportService::build` result (only `incident` is used).

### Retry schedule

`retrySchedule($attemptsMade, $seed)` returns the seconds to wait before the next try, `null` when done.
Max 6 attempts in total (first try + 5 retries): about 30 s, 1 min, 2 min, 4 min, 8 min, each with +-20 % jitter
(cap 1 h). With a seed (use the delivery id) the delay is deterministic; without, random. `retryBounds()` gives the
inclusive range.

### validateUrl

Rejects: anything that is not https (http only with `$allowHttp`), credentials in the URL, whitespace/control
characters or backslashes, bad ports, and (unless `$allowPrivate`) loopback, RFC1918, link-local (incl. `169.254.169.254`),
CGNAT, IPv6 ULA/link-local/loopback, IPv4-mapped IPv6, numeric IP spellings (`2130706433`, `0x7f.0.0.1`) and names like
`localhost`, `*.local`, `*.internal`, `*.lan`.
It is a static check: **it does not resolve DNS**. A public name can still resolve to a private address (DNS
rebinding). In the HTTP layer also: resolve the host yourself, run `isPrivateHost($ip)` on the result, connect to
that IP (cURL `CURLOPT_RESOLVE`), do not follow redirects (or re-validate each hop), set a 5-10 s timeout and cap the
response size. Nextcloud's `IClientService` already blocks local addresses when `allow_local_remote_servers` is false.

### ntfy

`ntfy()` returns `['headers' => ['Title','Priority','Tags'], 'body' => $message]` for `POST https://ntfy.sh/<topic>`.
Non-ASCII titles are RFC 2047 encoded, CR/LF stripped, priority clamped to 1..5, tags reduced to `[a-z0-9_+-]`.
It contains no secrets: add `Authorization` for a protected topic in the service layer. The topic name itself is a
shared secret on ntfy.sh, treat it as one.

### Verifying on the receiving side

The signed text is `"<timestamp>.<raw body>"`: verify the **raw bytes**, before any JSON parsing/re-serialising.
Reject when `|now - timestamp| > 300 s` (replay window) and compare in constant time.

bash / openssl:

```bash
ts="$HTTP_X_REWIND_TIMESTAMP"; sig="${HTTP_X_REWIND_SIGNATURE#sha256=}"
exp=$(printf '%s.%s' "$ts" "$body" | openssl dgst -sha256 -hmac "$SECRET" | awk '{print $NF}')
[ "$exp" = "$sig" ] && [ $(( $(date +%s) - ts )) -lt 300 ] && echo valid || echo INVALID
```

PHP:

```php
$body = file_get_contents('php://input');
$ts   = $_SERVER['HTTP_X_REWIND_TIMESTAMP'] ?? '';
$sig  = $_SERVER['HTTP_X_REWIND_SIGNATURE'] ?? '';
$exp  = 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, $secret);
if (!ctype_digit($ts) || abs(time() - (int)$ts) > 300 || !hash_equals($exp, $sig)) {
    http_response_code(401); exit;
}
```

Node (Express, `express.raw({type: 'application/json'})`):

```js
const crypto = require('crypto');
function valid(req, secret) {
  const ts = req.get('X-Rewind-Timestamp') || '';
  const sig = req.get('X-Rewind-Signature') || '';
  const exp = 'sha256=' + crypto.createHmac('sha256', secret).update(ts + '.').update(req.body).digest('hex');
  const a = Buffer.from(exp), b = Buffer.from(sig);
  return /^\d+$/.test(ts) && Math.abs(Date.now() / 1000 - Number(ts)) <= 300
    && a.length === b.length && crypto.timingSafeEqual(a, b);
}
```

Secret rotation: the receiver may accept two secrets at once (`verify()` takes a list).

## ReportBundle

```php
ReportBundle::build(array $report, array $chainProof, array $meta, ?string $sealSecret = null): array{json,html,sha256}
ReportBundle::verify(string $json, ?string $sealSecret = null): array{ok,reason?}
```

Inputs:

```php
$report     = $reportService->build($incident, $now);            // Report::build shape, used as is
$chainProof = [
    'links'   => [['seq' => 5, 'hash' => '<hex>', 'prev' => '<hex>|null'], ...],  // the incident's journal rows
    'anchor'  => 'rwa1:9120:1700000999:<hex>',                    // current stored anchor, or null
    'verdict' => HashChain::verify($rows, $secret, $anchor),      // optional; null renders "Not verified"
];
$meta       = ['generated' => time(), 'version' => '0.4.0', 'instance' => 'cloud.example.com', 'generatedBy' => 'admin'];
```

`json` (canonical, compact; the report keeps its original types, no numeric-string normalisation):

```json
{"chain":{"anchor":"rwa1:...","links":[...],"verdict":{"checked":4,"firstBroken":null,"legacy":0,"ok":true}},
 "format":"rewind-forensic-bundle","manifest":{"algorithm":"sha256","bundle":"<hex>","canonicalization":"rewind-canonical-json-v1",
 "sections":{"chain":"<hex>","meta":"<hex>","report":"<hex>"},"seal":"<hmac, only with $sealSecret>"},
 "meta":{...},"report":{...},"version":1}
```

`sha256` equals `manifest.bundle`: the SHA-256 of the canonical JSON of `{meta, report, chain}`. It is printed in the
signature block of the HTML, so a printed report can be matched against the JSON file.

`verify()` reasons: `invalid_json`, `bad_format`, `section_mismatch:<meta|report|chain>`, `bundle_mismatch`,
`chain_inconsistent` (links not contiguous / prev pointers broken / anchor contradicts a link), `seal_mismatch`.
It is whitespace-insensitive (a pretty-printed copy verifies). Independent check with plain tools is possible: parse,
re-encode canonically (spec above), SHA-256.

The HTML is one file: inline CSS, one inline SVG chart, no external assets, a CSP meta tag
(`default-src 'none'`), A4 `@page`, every dynamic value passed through `htmlspecialchars`. Sections: summary,
integrity verdict, timeline (chart + key moments + freezes), affected files (first 200, flagged first), recovery,
signature block (bundle hash, optional seal, chain record count, blank lines for name/date/signature).
Print from the browser or convert server side (`wkhtmltopdf`, headless Chromium).

Note: the plain hash protects against accidental and naive edits. Anyone can rebuild a consistent bundle from edited
data. For authenticity pass `$sealSecret` (an HMAC with a server secret), and/or keep the bundle hash in the
incident record / mail it to the admin when the export is created.

## Security notes

- **Chain secret**: 32+ random bytes (`bin2hex(random_bytes(32))`), generated once at install/upgrade and stored with
  `IAppConfig::setValueString(..., sensitive: true)` (encrypted in the DB with the instance secret).
  Never log it, never ship it in exports/webhooks. Rotating it breaks verification of old rows: store a `key_id`
  next to each row (or start a new chain epoch with `seq` continuing and a note in the anchor history) before rotating.
  An attacker with DB write access but without the secret cannot forge links; an attacker with the secret
  (root on the server) can, so anchors should leave the box (mail/webhook/ntfy/off-site log).
- **Webhook secret**: per endpoint, 32+ random bytes, shown once, stored encrypted (`ICrypto::encrypt`) or sensitive
  app config. Do not reuse the chain secret. Send over https only.
- **Replay window**: 300 s default, the timestamp is inside the signature. Sender and receiver need NTP. The
  delivery UUID lets receivers dedupe replays inside the window.
- **Constant time**: all comparisons use `hash_equals`.
- **Payload**: contains personal data (account id, device name) and masked file names. Mention it in the admin UI.
- **Verification cost**: `verify()` is linear; stream rows with a generator and run it in a background job, not in a request.

## Wiring suggestions (for the app owner)

1. **Schema (migration 0.4.0)**: add to the journal table `seq` (bigint, unique, nullable), `prev` (char 64, null),
   `hash` (char 64, null). Legacy rows keep NULLs. One global chain (not per user) so deleting a user's rows is
   visible; if per-user chains are preferred keep one anchor per user.
2. **Where to chain**: in `Journal::add()`, inside one transaction: read the last `(seq, hash)` with
   `SELECT ... ORDER BY seq DESC LIMIT 1` (use `FOR UPDATE` on MySQL/PostgreSQL; on SQLite the write lock is global),
   build the record from the *values you store* (`ts, uid, action, path, old_path, file_id, size, client, flags`, cast
   to int/string/null), call `HashChain::link($lastHash, $record, $secret, $lastSeq + 1)`, insert the row with
   `seq/prev/hash`. A "tail cache" in app config avoids the SELECT but is not safe with concurrent writers.
   Do the same for incident rows (`rw_incident`) with a separate sequence or a `kind` field inside the record.
3. **Verify**: `Journal::chainRows()` as a generator ordered by `seq`, mapped to
   `['seq','prev','hash','record' => [...]]`, passed to `HashChain::verify($rows, $secret, $anchor)`. Run it from a
   daily `TimedJob`, plus on demand before an export. On failure: admin notification + webhook event
   (`integrity.broken`), keep `firstBroken` in app config for the dashboard.
4. **Anchor**: after each verified run (and e.g. every 1000 rows) compute
   `HashChain::anchor($lastHash, $lastSeq, time())`, store it in `IAppConfig` (`chain_anchor`) **and** send it off the
   server: include it in the daily/weekly mail and webhook, optionally ntfy. Keep the last N anchors
   (`chain_anchor_history`, JSON list) so you can compare against an older mail. Update the anchor only after a
   successful verify, otherwise an attacker's truncation becomes the new truth.
5. **Retention purge**: purging old rows is fine (chain may start anywhere). Never purge the newest row; after a
   purge the verification just starts at the new first row.
6. **Webhooks**: table `rw_webhook_delivery(id, url, event, body, attempt, next_try, status, delivery_id)`.
   On an incident: `$body = json_encode(SignedWebhook::payload($incident, 'incident.frozen'))`, validate the URL at
   save time **and** before each send (`validateUrl`), insert the delivery, try once inline with a short timeout.
   On failure: `next_try = now + SignedWebhook::retrySchedule($attempt, $deliveryId)`; `null` = mark `failed` and
   notify the admins in-app. A `TimedJob` with interval 60 s (`setInterval(60)`) picks rows
   `WHERE status='pending' AND next_try <= now ORDER BY next_try LIMIT 20`, re-signs with a fresh timestamp
   (`sign($body, $secret, time(), $event, $deliveryId)`), POSTs, and updates the row. Treat 2xx as success, 4xx
   (except 408/429) as permanent failure, 5xx/network as retry.
7. **Export**: `ReportBundle::build($report, ['links' => ..., 'anchor' => ..., 'verdict' => HashChain::verify(...)], $meta, $sealSecret)`;
   offer `json` and `html` as downloads (`Content-Disposition: attachment`, for html also
   `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'`), log `sha256` in the incident row.
8. **Docs/UI**: a "Test webhook" button sending `webhook.test`, and the receiver snippets above.

## Limitations

- A chain proves "unchanged since written", not "true when written": an attacker who controls the server before
  the event (or who holds the secret) can write plausible rows.
- No DNS resolution inside `validateUrl` (see above).
- `ReportBundle::verify()` checks hashes and link structure only; it cannot recompute link HMACs because records
  are not included in the bundle (use `HashChain::verify` on the live database for that).
- The bundle contains the report as given, including full file paths of affected files (it is meant for the
  account owner / admin / investigators), unlike webhook payloads.
- Float canonicalisation relies on PHP's `sprintf('%e')`; integer-valued data is the recommended record content.
