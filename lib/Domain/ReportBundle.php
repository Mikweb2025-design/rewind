<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Domain;

/**
 * Forensic export of an incident report: canonical JSON (report + chain proof + meta + SHA-256 manifest) and a
 * print optimised standalone HTML page that quotes the bundle hash. Pure functions.
 *
 * The manifest hashes every section and the whole content, so any later edit of the JSON is detected by verify().
 * A plain hash proves integrity only; pass $sealSecret to build()/verify() to add an HMAC seal that also proves the
 * bundle was produced by the instance that owns the secret.
 */
final class ReportBundle {
	public const FORMAT = 'rewind-forensic-bundle';
	public const VERSION = 1;
	private const SECTIONS = ['meta', 'report', 'chain'];

	/**
	 * @param array $report ReportService::build output
	 * @param array{links?:list<array{seq:int,hash:string,prev:?string}>,anchor?:?string,verdict?:?array} $chainProof links of the incident's records, anchor string and the HashChain::verify result
	 * @param array{generated?:int,version?:string,instance?:string,generatedBy?:string} $meta
	 * @return array{json:string,html:string,sha256:string}
	 */
	public static function build(array $report, array $chainProof, array $meta, ?string $sealSecret = null): array {
		$links = [];
		foreach ((array)($chainProof['links'] ?? []) as $l) {
			$links[] = ['seq' => (int)($l['seq'] ?? 0), 'hash' => (string)($l['hash'] ?? ''), 'prev' => isset($l['prev']) && $l['prev'] !== '' ? (string)$l['prev'] : null];
		}
		$verdict = $chainProof['verdict'] ?? null;
		$chain = [
			'links' => $links,
			'anchor' => isset($chainProof['anchor']) && $chainProof['anchor'] !== '' ? (string)$chainProof['anchor'] : null,
			'verdict' => is_array($verdict) ? [
				'ok' => (bool)($verdict['ok'] ?? false), 'checked' => (int)($verdict['checked'] ?? 0), 'legacy' => (int)($verdict['legacy'] ?? 0),
				'firstBroken' => is_array($verdict['firstBroken'] ?? null) ? ['seq' => (int)$verdict['firstBroken']['seq'], 'reason' => (string)$verdict['firstBroken']['reason']] : null,
			] : null,
		];
		$meta = [
			'generated' => (int)($meta['generated'] ?? ($report['generated'] ?? 0)),
			'version' => (string)($meta['version'] ?? ''),
			'instance' => (string)($meta['instance'] ?? ''),
			'generatedBy' => (string)($meta['generatedBy'] ?? ''),
		];
		$content = ['meta' => $meta, 'report' => $report, 'chain' => $chain];
		$manifest = ['algorithm' => 'sha256', 'canonicalization' => 'rewind-canonical-json-v1', 'sections' => [], 'bundle' => ''];
		foreach (self::SECTIONS as $s) {
			$manifest['sections'][$s] = hash('sha256', self::canon($content[$s]));
		}
		$manifest['bundle'] = hash('sha256', self::canon($content));
		if ($sealSecret !== null && $sealSecret !== '') {
			$manifest['seal'] = hash_hmac('sha256', $manifest['bundle'], $sealSecret);
		}
		$doc = ['format' => self::FORMAT, 'version' => self::VERSION] + $content + ['manifest' => $manifest];
		return [
			'json' => self::canon($doc),
			'html' => self::html($report, $chain, $meta, $manifest),
			'sha256' => $manifest['bundle'],
		];
	}

	/** @return array{ok:bool,reason?:string} structural + hash verification of an exported JSON bundle */
	public static function verify(string $json, ?string $sealSecret = null): array {
		try {
			$d = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return ['ok' => false, 'reason' => 'invalid_json'];
		}
		if (!is_array($d) || ($d['format'] ?? null) !== self::FORMAT || (int)($d['version'] ?? 0) !== self::VERSION
			|| !isset($d['manifest']['sections'], $d['manifest']['bundle']) || !is_array($d['manifest']['sections'])) {
			return ['ok' => false, 'reason' => 'bad_format'];
		}
		$content = [];
		foreach (self::SECTIONS as $s) {
			if (!array_key_exists($s, $d) || !is_array($d[$s])) {
				return ['ok' => false, 'reason' => 'bad_format'];
			}
			$content[$s] = $d[$s];
			if (!hash_equals((string)($d['manifest']['sections'][$s] ?? ''), hash('sha256', self::canon($d[$s])))) {
				return ['ok' => false, 'reason' => 'section_mismatch:' . $s];
			}
		}
		if (!hash_equals((string)$d['manifest']['bundle'], hash('sha256', self::canon($content)))) {
			return ['ok' => false, 'reason' => 'bundle_mismatch'];
		}
		$prev = null;
		$prevSeq = null;
		foreach ((array)($d['chain']['links'] ?? []) as $l) {
			if (!is_array($l) || !isset($l['seq'], $l['hash']) || preg_match('/^[0-9a-f]{64}$/', (string)$l['hash']) !== 1) {
				return ['ok' => false, 'reason' => 'chain_inconsistent'];
			}
			if ($prevSeq !== null && ((int)$l['seq'] !== $prevSeq + 1 || ($l['prev'] ?? null) !== $prev)) {
				return ['ok' => false, 'reason' => 'chain_inconsistent'];
			}
			$prev = $l['hash'];
			$prevSeq = (int)$l['seq'];
		}
		$anchor = $d['chain']['anchor'] ?? null;
		if ($anchor !== null) {
			$a = HashChain::parseAnchor((string)$anchor);
			if ($a === null) {
				return ['ok' => false, 'reason' => 'chain_inconsistent'];
			}
			foreach ((array)$d['chain']['links'] as $l) {
				if ((int)$l['seq'] === $a['seq'] && $l['hash'] !== $a['hash']) {
					return ['ok' => false, 'reason' => 'chain_inconsistent'];
				}
			}
		}
		if ($sealSecret !== null && $sealSecret !== '') {
			$seal = (string)($d['manifest']['seal'] ?? '');
			if ($seal === '' || !hash_equals(hash_hmac('sha256', (string)$d['manifest']['bundle'], $sealSecret), $seal)) {
				return ['ok' => false, 'reason' => 'seal_mismatch'];
			}
		}
		return ['ok' => true];
	}

	private static function canon(mixed $v): string {
		return HashChain::canonicalJson($v, false);
	}

	private static function e(mixed $v): string {
		return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
	}

	private static function t(int $ts): string {
		return $ts > 0 ? gmdate('Y-m-d H:i:s', $ts) . ' UTC' : '-';
	}

	private static function html(array $report, array $chain, array $meta, array $manifest): string {
		$e = self::e(...);
		$inc = (array)($report['incident'] ?? []);
		$stats = (array)($report['stats'] ?? []);
		$verdict = $chain['verdict'];
		if ($verdict === null) {
			$vClass = 'unk';
			$vText = 'Not verified: no chain verification result was supplied.';
		} elseif ($verdict['ok']) {
			$vClass = 'ok';
			$vText = 'Intact: ' . $verdict['checked'] . ' journal records verified, no gaps, no modifications' . ($verdict['legacy'] > 0 ? ' (' . $verdict['legacy'] . ' older records predate the chain and are not covered)' : '') . '.';
		} else {
			$vClass = 'bad';
			$vText = 'TAMPERING DETECTED at record #' . ($verdict['firstBroken']['seq'] ?? '?') . ': ' . ($verdict['firstBroken']['reason'] ?? 'unknown') . '.';
		}
		$h = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:">'
			. '<title>Rewind incident report #' . $e($inc['id'] ?? '') . '</title><style>' . self::css() . '</style></head><body><main>';
		$h .= '<header><h1>Incident report #' . $e($inc['id'] ?? '') . '</h1><p class="sub">Account ' . $e($inc['uid'] ?? '') . ' &middot; device ' . $e($inc['client'] ?? '')
			. ' &middot; status ' . $e($inc['status'] ?? '') . ' &middot; score ' . $e($inc['score'] ?? 0) . '/100</p></header>';
		$h .= '<section class="verdict ' . $vClass . '"><h2>Integrity verdict</h2><p>' . $e($vText) . '</p>'
			. ($chain['anchor'] !== null ? '<p class="mono">Anchor ' . $e($chain['anchor']) . '</p>' : '<p class="mono">No anchor: truncation of the newest records cannot be excluded.</p>') . '</section>';
		$h .= '<section><h2>Summary</h2><table class="kv">'
			. self::kv('Attack started', self::t((int)($inc['started'] ?? 0))) . self::kv('Last activity', self::t((int)($inc['lastSeen'] ?? 0)))
			. self::kv('Duration', ($stats['duration'] ?? 0) . ' s') . self::kv('Events from the device', $stats['events'] ?? 0)
			. self::kv('Flagged events', $stats['flagged'] ?? 0) . self::kv('Time to containment', isset($stats['timeToContain']) ? $stats['timeToContain'] . ' s' : 'not contained')
			. self::kv('Decoy files hit', $report['decoysHit'] ?? 0) . self::kv('Affected files', $report['affectedTotal'] ?? 0)
			. self::kv('Reasons', implode(', ', array_map('strval', (array)($inc['reasons'] ?? [])))) . self::kv('Report generated', self::t((int)($meta['generated'] ?? 0)))
			. '</table></section>';
		$h .= '<section><h2>Timeline</h2>' . self::chart((array)($report['timeline'] ?? [])) . '<table class="grid"><thead><tr><th>Time</th><th>Event</th><th>Detail</th></tr></thead><tbody>';
		foreach ((array)($report['moments'] ?? []) as $m) {
			$h .= '<tr><td class="mono">' . $e(self::t((int)($m['ts'] ?? 0))) . '</td><td>' . $e($m['what'] ?? '') . '</td><td>' . (isset($m['n']) ? $e($m['n']) . ' files' : '') . '</td></tr>';
		}
		foreach ((array)($report['freezes'] ?? []) as $f) {
			$h .= '<tr><td class="mono">' . $e(self::t((int)($f['started'] ?? 0))) . '</td><td>freeze</td><td>' . $e(($f['client'] ?? '') === '' || ($f['client'] ?? null) === null ? 'whole account' : $f['client'])
				. (($f['ended'] ?? null) !== null ? ' until ' . $e(self::t((int)$f['ended'])) : ' (still active)') . '</td></tr>';
		}
		$h .= '</tbody></table></section>';
		$aff = (array)($report['affected'] ?? []);
		$h .= '<section><h2>Affected files</h2><p>' . $e($report['affectedTotal'] ?? count($aff)) . ' files touched, ' . $e(min(count($aff), 200)) . ' listed (flagged first).</p><table class="grid"><thead><tr><th>Last change</th><th>Action</th><th>Path</th><th>Signals</th></tr></thead><tbody>';
		foreach (array_slice($aff, 0, 200) as $a) {
			$h .= '<tr><td class="mono">' . $e(self::t((int)($a['ts'] ?? 0))) . '</td><td>' . $e($a['action'] ?? '') . '</td><td class="path">' . $e($a['path'] ?? '') . '</td><td>' . $e(implode(', ', (array)($a['signals'] ?? []))) . '</td></tr>';
		}
		$h .= '</tbody></table></section>';
		$op = $report['operation'] ?? null;
		if (is_array($op)) {
			$h .= '<section><h2>Recovery</h2><p>Rewind operation #' . $e($op['id'] ?? '') . ' at ' . $e(self::t((int)($op['created'] ?? 0))) . ', status ' . $e($op['status'] ?? '') . ', ' . $e(array_sum(array_map('intval', (array)($op['counts'] ?? [])))) . ' files restored.</p></section>';
		}
		$h .= '<section class="sig"><h2>Signature block</h2><p>Bundle SHA-256 (canonical JSON, see manifest):</p><p class="mono hash">' . $e($manifest['bundle']) . '</p>'
			. (isset($manifest['seal']) ? '<p>Instance seal (HMAC-SHA256): <span class="mono">' . $e($manifest['seal']) . '</span></p>' : '')
			. '<p>Chain records covered: ' . $e(count($chain['links'])) . ' &middot; generated by ' . $e($meta['generatedBy'] !== '' ? $meta['generatedBy'] : 'Rewind') . ' ' . $e($meta['version']) . ($meta['instance'] !== '' ? ' &middot; ' . $e($meta['instance']) : '') . '</p>'
			. '<div class="lines"><div>Name / role<span></span></div><div>Date<span></span></div><div>Signature<span></span></div></div></section>';
		return $h . '</main></body></html>';
	}

	private static function kv(string $k, mixed $v): string {
		return '<tr><th>' . self::e($k) . '</th><td>' . self::e($v) . '</td></tr>';
	}

	private static function chart(array $tl): string {
		if ($tl === []) {
			return '';
		}
		$max = 1;
		foreach ($tl as $b) {
			$max = max($max, (int)($b['total'] ?? 0));
		}
		$n = count($tl);
		$w = 680;
		$bw = max(1.0, $w / $n);
		$s = '<svg viewBox="0 0 ' . $w . ' 90" width="100%" height="90" role="img" aria-label="Events per interval"><rect width="' . $w . '" height="90" fill="#f4f4f4"/>';
		foreach ($tl as $i => $b) {
			$t = (int)($b['total'] ?? 0);
			$f = (int)($b['flagged'] ?? 0);
			$x = round($i * $bw, 2);
			$ht = round(80 * $t / $max, 2);
			$hf = round(80 * min($f, $t) / $max, 2);
			if ($t > 0) {
				$s .= '<rect x="' . $x . '" y="' . (85 - $ht) . '" width="' . max(0.8, round($bw - 0.4, 2)) . '" height="' . $ht . '" fill="#6b7280"/>';
			}
			if ($hf > 0) {
				$s .= '<rect x="' . $x . '" y="' . (85 - $hf) . '" width="' . max(0.8, round($bw - 0.4, 2)) . '" height="' . $hf . '" fill="#b91c1c"/>';
			}
		}
		return $s . '</svg><p class="legend"><i class="g"></i> events <i class="r"></i> flagged (peak ' . $max . ' per interval)</p>';
	}

	private static function css(): string {
		return '@page{size:A4;margin:16mm}*{box-sizing:border-box}body{font:10pt/1.45 -apple-system,"Segoe UI",Helvetica,Arial,sans-serif;color:#111;background:#fff;margin:0}'
			. 'main{max-width:182mm;margin:0 auto;padding:8mm}h1{font-size:20pt;margin:0 0 2mm}h2{font-size:12pt;margin:6mm 0 2mm;border-bottom:1px solid #999;padding-bottom:1mm}'
			. '.sub{color:#444;margin:0}.mono{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:8.5pt;word-break:break-all}.hash{font-size:9pt}'
			. 'table{border-collapse:collapse;width:100%}.grid th,.grid td{border:1px solid #ccc;padding:1mm 2mm;text-align:left;vertical-align:top;font-size:8.5pt}.grid th{background:#eee}'
			. '.kv th{width:45mm;text-align:left;font-weight:600;padding:.8mm 2mm 0.8mm 0}.kv td{padding:.8mm 0}.path{word-break:break-all}tr{break-inside:avoid}section{break-inside:auto}.sig,.verdict{break-inside:avoid}'
			. '.verdict{border:2px solid;padding:2mm 4mm;border-radius:2mm}.verdict h2{border:0;margin:0 0 1mm}.verdict.ok{border-color:#15803d;background:#f0fdf4}.verdict.bad{border-color:#b91c1c;background:#fef2f2}.verdict.unk{border-color:#a16207;background:#fefce8}'
			. '.lines{display:flex;gap:6mm;margin-top:12mm}.lines div{flex:1;font-size:8pt;color:#444}.lines span{display:block;border-top:1px solid #111;margin-top:10mm}'
			. '.legend{font-size:8pt;color:#444}.legend i{display:inline-block;width:3mm;height:3mm;vertical-align:middle}.g{background:#6b7280}.r{background:#b91c1c}'
			. '@media print{main{padding:0}}';
	}
}
