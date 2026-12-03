<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Rewind\Domain\Detector;
use OCA\Rewind\Domain\SignedWebhook;
use OCP\IAppConfig;

/** App wide settings (admin page). */
class Config {
	public const APP = 'rewind';
	public const MODES = ['observe', 'client', 'user'];
	public const EXFIL_MODES = ['warn', 'client', 'revoke'];
	public const CHANNEL_LEVELS = ['frozen', 'all'];
	public const DEFAULTS = [
		'enabled' => true, 'mode' => 'observe', 'observe_level' => Detector::OBSERVE, 'freeze_level' => Detector::FREEZE,
		'window' => 300, 'min_events' => 50, 'retention_days' => 90, 'email' => '', 'excluded_users' => [], 'installed_at' => 0,
		'canary' => true, 'canary_folders' => ['Documents', 'Photos'],
		// 0.4.0 data theft guard (thresholds are floors: the account's own normal is learned on top)
		'exfil' => true, 'exfil_mode' => 'warn', 'exfil_download_files' => 100, 'exfil_download_mb' => 500, 'exfil_links' => 10, 'exfil_trash' => 200, 'exfil_versions' => 500, 'exfil_excluded' => [],
		// 0.4.0 alert channels
		'webhook_url' => '', 'webhook_secret' => '', 'ntfy_server' => 'https://ntfy.sh', 'ntfy_topic' => '', 'ntfy_token' => '', 'channel_level' => 'frozen',
		// 0.4.0 tamper evident journal
		'chain_started' => 0, 'chain_legacy_id' => 0,
	];

	public function __construct(private IAppConfig $cfg) {
	}

	/** 'enabled' is reserved: Nextcloud stores the app's own enable state under that key. */
	private function key(string $k): string {
		return $k === 'enabled' ? 'protection' : $k;
	}

	/** every setting; secrets only when $secrets (never sent to the browser: it gets booleans instead) */
	public function all(bool $secrets = true): array {
		$out = [];
		foreach (self::DEFAULTS as $k => $d) {
			$out[$k] = $this->get($k);
		}
		if (!$secrets) {
			$out['webhook_secret_set'] = $out['webhook_secret'] !== '';
			$out['ntfy_token_set'] = $out['ntfy_token'] !== '';
			unset($out['webhook_secret'], $out['ntfy_token']);
		}
		return $out;
	}

	public function set(string $k, mixed $v): void {
		match (true) {
			is_bool(self::DEFAULTS[$k]) => $this->cfg->setValueBool(self::APP, $this->key($k), (bool)$v),
			is_int(self::DEFAULTS[$k]) => $this->cfg->setValueInt(self::APP, $this->key($k), (int)$v),
			is_array(self::DEFAULTS[$k]) => $this->cfg->setValueArray(self::APP, $this->key($k), (array)$v),
			default => $this->cfg->setValueString(self::APP, $this->key($k), (string)$v, false, in_array($k, ['webhook_secret', 'ntfy_token'], true)),
		};
	}

	/** new random webhook secret (shown once on the admin page) */
	public function rotateWebhookSecret(): string {
		$s = bin2hex(random_bytes(24));
		$this->set('webhook_secret', $s);
		return $s;
	}

	public function get(string $k): mixed {
		$d = self::DEFAULTS[$k];
		if (is_bool($d)) {
			return $this->cfg->getValueBool(self::APP, $this->key($k), $d);
		}
		if (is_int($d)) {
			return $this->cfg->getValueInt(self::APP, $this->key($k), $d);
		}
		if (is_array($d)) {
			return $this->cfg->getValueArray(self::APP, $this->key($k), $d);
		}
		return $this->cfg->getValueString(self::APP, $this->key($k), $d);
	}

	/** @return list<string> invalid fields */
	public function save(array $in): array {
		$bad = [];
		foreach ($in as $k => $v) {
			if (!array_key_exists($k, self::DEFAULTS) || in_array($k, ['installed_at', 'chain_started', 'chain_legacy_id'], true)) {
				continue;
			}
			switch ($k) {
				case 'enabled':
					$this->cfg->setValueBool(self::APP, $this->key($k), filter_var($v, FILTER_VALIDATE_BOOLEAN));
					break;
				case 'mode':
					in_array($v, self::MODES, true) ? $this->cfg->setValueString(self::APP, $k, $v) : $bad[] = $k;
					break;
				case 'observe_level':
				case 'freeze_level':
				case 'window':
				case 'min_events':
				case 'retention_days':
					$r = ['observe_level' => [10, 90], 'freeze_level' => [20, 100], 'window' => [60, 3600], 'min_events' => [10, 5000], 'retention_days' => [7, 730]][$k];
					is_numeric($v) && (int)$v >= $r[0] && (int)$v <= $r[1] ? $this->cfg->setValueInt(self::APP, $k, (int)$v) : $bad[] = $k;
					break;
				case 'email':
					$v = trim((string)$v);
					$v === '' || filter_var($v, FILTER_VALIDATE_EMAIL) ? $this->cfg->setValueString(self::APP, $k, $v) : $bad[] = $k;
					break;
				case 'exfil':
					$this->cfg->setValueBool(self::APP, $k, filter_var($v, FILTER_VALIDATE_BOOLEAN));
					break;
				case 'exfil_mode':
					in_array($v, self::EXFIL_MODES, true) ? $this->cfg->setValueString(self::APP, $k, $v) : $bad[] = $k;
					break;
				case 'channel_level':
					in_array($v, self::CHANNEL_LEVELS, true) ? $this->cfg->setValueString(self::APP, $k, $v) : $bad[] = $k;
					break;
				case 'exfil_download_files':
				case 'exfil_download_mb':
				case 'exfil_links':
				case 'exfil_trash':
				case 'exfil_versions':
					$r = ['exfil_download_files' => [10, 100000], 'exfil_download_mb' => [10, 1000000], 'exfil_links' => [2, 10000], 'exfil_trash' => [10, 100000], 'exfil_versions' => [10, 1000000]][$k];
					is_numeric($v) && (int)$v >= $r[0] && (int)$v <= $r[1] ? $this->cfg->setValueInt(self::APP, $k, (int)$v) : $bad[] = $k;
					break;
				case 'exfil_excluded':
					$list = is_string($v) ? preg_split('/[\s,]+/', $v) : (array)$v;
					$this->cfg->setValueArray(self::APP, $k, array_values(array_unique(array_filter(array_map('trim', array_map('strval', $list))))));
					break;
				case 'webhook_url':
					$v = trim((string)$v);
					if ($v === '') {
						$this->cfg->setValueString(self::APP, $k, '');
					} elseif (SignedWebhook::validateUrl($v, true, true)['ok'] ?? false) {
						$this->cfg->setValueString(self::APP, $k, $v);
						if ($this->get('webhook_secret') === '') {
							$this->cfg->setValueString(self::APP, 'webhook_secret', bin2hex(random_bytes(24)), false, true);
						}
					} else {
						$bad[] = $k;
					}
					break;
				case 'ntfy_server':
					$v = rtrim(trim((string)$v), '/');
					$v === '' || preg_match('#^https?://[^\s/]+(/[^\s]*)?$#i', $v) === 1 ? $this->cfg->setValueString(self::APP, $k, $v === '' ? 'https://ntfy.sh' : $v) : $bad[] = $k;
					break;
				case 'ntfy_topic':
					$v = trim((string)$v);
					$v === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v) === 1 ? $this->cfg->setValueString(self::APP, $k, $v) : $bad[] = $k;
					break;
				case 'ntfy_token':
					$v = trim((string)$v);
					// never sent back to the browser: an empty value keeps the stored one, "-" clears it
					if ($v === '-') {
						$this->cfg->setValueString(self::APP, $k, '', false, true);
					} elseif ($v !== '') {
						$this->cfg->setValueString(self::APP, $k, $v, false, true);
					}
					break;
				case 'webhook_secret':
					break;
				case 'canary':
					$this->cfg->setValueBool(self::APP, $k, filter_var($v, FILTER_VALIDATE_BOOLEAN));
					break;
				case 'canary_folders':
					// top-level folder names only
					$list = is_string($v) ? preg_split('/\s*,\s*/', $v) : (array)$v;
					$list = array_map(fn ($f) => trim(str_replace(['\\', '..'], '', (string)$f), " /"), $list);
					$list = array_values(array_unique(array_filter($list, fn ($f) => $f !== '' && !str_contains($f, '/') && mb_strlen($f) <= 200)));
					count($list) <= 10 ? $this->cfg->setValueArray(self::APP, $k, $list) : $bad[] = $k;
					break;
				case 'excluded_users':
					$list = is_string($v) ? preg_split('/[\s,]+/', $v) : (array)$v;
					$this->cfg->setValueArray(self::APP, $k, array_values(array_unique(array_filter(array_map('trim', array_map('strval', $list))))));
					break;
			}
		}
		return $bad;
	}

	/** first start: observe only for the first week */
	public function touchInstall(int $now): void {
		if ($this->get('installed_at') === 0) {
			$this->cfg->setValueInt(self::APP, 'installed_at', $now);
		}
	}
}
