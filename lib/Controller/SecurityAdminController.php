<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Controller;

use OCA\Rewind\AppInfo\Application;
use OCA\Rewind\Domain\AttackDrill;
use OCA\Rewind\Domain\ReportBundle;
use OCA\Rewind\Service\AttackDrillService;
use OCA\Rewind\Service\ChainService;
use OCA\Rewind\Service\ChannelService;
use OCA\Rewind\Service\Config;
use OCA\Rewind\Service\DrillService;
use OCA\Rewind\Service\LockdownService;
use OCA\Rewind\Service\PostureService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;

/** Administrators only (no NoAdminRequired): instance score and fixes, attack drill, integrity check, alert channels, lockdown of other accounts. */
class SecurityAdminController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private ITimeFactory $time,
		private Config $config,
		private PostureService $posture,
		private AttackDrillService $attack,
		private ChainService $chain,
		private ChannelService $channels,
		private LockdownService $lockdown,
		private DrillService $drill,
		private IUserManager $users,
		private IAppConfig $app,
		private IAppManager $apps,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return $this->session->getUser()?->getUID() ?? throw new \RuntimeException('no user');
	}

	/** one click fixes of the instance score */
	public function postureFix(string $id, string $value = ''): JSONResponse {
		$now = $this->time->getTime();
		switch ($id) {
			case 'shield_mode':
				$this->config->save(['enabled' => true, 'mode' => 'client']);
				break;
			case 'decoys_enabled':
				$this->config->save(['canary' => true, 'enabled' => true]);
				break;
			case 'alert_email':
				$bad = $this->config->save(['email' => $value]);
				if ($bad !== [] || trim($value) === '') {
					return new JSONResponse(['error' => 'email'], Http::STATUS_BAD_REQUEST);
				}
				break;
			case 'run_drill':
				$n = 0;
				foreach (array_slice($this->drill->accounts(), 0, 25) as $u) {
					$this->drill->run($u, $now);
					$n++;
				}
				return new JSONResponse(['ok' => true, 'accounts' => $n]);
			case 'verify':
				return new JSONResponse(['ok' => true] + $this->verifyNow());
			default:
				return new JSONResponse(['error' => 'unknown'], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['ok' => true]);
	}

	/** seal the journal now, check the chain, the anchors and the seals; remember the verdict for the score */
	public function verify(): JSONResponse {
		return new JSONResponse($this->verifyNow());
	}

	private function verifyNow(): array {
		$now = $this->time->getTime();
		$this->chain->start($now);
		$this->chain->seal($now, true);
		$r = $this->chain->verify($now);
		$this->app->setValueString(Config::APP, 'chain_state', $r['ok'] ? 'ok' : 'broken', true);
		$this->app->setValueInt(Config::APP, 'chain_checked', $now, true);
		return $r + ['checkedAt' => $now, 'recent' => $this->chain->recent(8)];
	}

	public function integrity(): JSONResponse {
		return new JSONResponse(['started' => $this->config->get('chain_started') ?: null, 'legacyRows' => $this->config->get('chain_legacy_id'), 'anchor' => $this->chain->lastAnchor(), 'state' => $this->app->getValueString(Config::APP, 'chain_state', 'unknown', true),
			'checkedAt' => $this->app->getValueInt(Config::APP, 'chain_checked', 0, true) ?: null, 'recent' => $this->chain->recent(8)]);
	}

	public function channelTest(string $channel): JSONResponse {
		if (!in_array($channel, ['webhook', 'ntfy'], true)) {
			return new JSONResponse(['error' => 'channel'], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse($this->channels->test($channel, $this->uid()));
	}

	public function channelStats(): JSONResponse {
		return new JSONResponse(['stats' => $this->channels->stats(), 'configured' => $this->channels->configured()]);
	}

	/** the signing secret of the webhook (shown to the admin who sets up the receiver) */
	public function webhookSecret(bool $rotate = false): JSONResponse {
		if ($rotate) {
			return new JSONResponse(['secret' => $this->config->rotateWebhookSecret()]);
		}
		return new JSONResponse(['secret' => (string)$this->config->get('webhook_secret')]);
	}

	// ---- attack drill

	public function attackStart(): JSONResponse {
		$r = $this->attack->start($this->uid(), $this->time->getTime());
		return new JSONResponse($r, $r['ok'] ? Http::STATUS_OK : Http::STATUS_CONFLICT);
	}

	public function attackStep(int $id): JSONResponse {
		return new JSONResponse($this->attack->step($id, $this->uid(), $this->time->getTime()));
	}

	public function attackAbort(int $id): JSONResponse {
		$this->attack->abort($id, $this->uid(), $this->time->getTime());
		return new JSONResponse(['ok' => true]);
	}

	public function attackHistory(): JSONResponse {
		return new JSONResponse(['history' => $this->attack->history($this->uid(), 10), 'folder' => AttackDrill::FOLDER]);
	}

	/** printable report of one drill (save as PDF from the browser) */
	#[NoCSRFRequired]
	public function attackReport(int $id, string $format = 'html'): Http\Response {
		$d = $this->attack->find($id, $this->uid());
		if ($d === null || $d['result'] === null) {
			return new JSONResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		$r = $d['result'];
		$report = ['incident' => ['id' => 0, 'uid' => $d['uid'], 'client' => AttackDrill::CLIENT, 'status' => 'drill', 'score' => 0, 'files' => (int)$r['encrypted'], 'started' => $d['started'], 'lastSeen' => $d['finished'] ?? $d['started'], 'reasons' => ['attack_drill'], 'sample' => []],
			'generated' => $this->time->getTime(), 'drill' => $r, 'stats' => ['events' => (int)$r['encrypted'], 'flagged' => (int)$r['encrypted'], 'byAction' => [], 'timeToContain' => $r['freezeMs'] === null ? null : (int)round($r['freezeMs'] / 1000), 'duration' => (int)(($d['finished'] ?? $d['started']) - $d['started'])],
			'moments' => [], 'timeline' => [], 'affected' => [], 'affectedTotal' => 0];
		$now = $this->time->getTime();
		$proof = $this->chain->proof($d['uid'], $d['started'] - 60, $now, $now);
		$b = ReportBundle::build($report, $proof, ['generated' => $now, 'version' => $this->apps->getAppVersion(Application::APP_ID), 'instance' => '', 'generatedBy' => $this->uid()], $this->chain->secret());
		return SecurityController::bundleResponse($b, $format, 'rewind-attack-drill-' . $id);
	}

	// ---- lockdown of any account

	public function lockdownList(): JSONResponse {
		return new JSONResponse(['active' => $this->lockdown->allActive()]);
	}

	public function lockdownSet(string $uid, bool $lift = false): JSONResponse {
		if (!$this->users->userExists($uid)) {
			return new JSONResponse(['error' => 'unknown_user'], Http::STATUS_NOT_FOUND);
		}
		$now = $this->time->getTime();
		if ($lift) {
			return new JSONResponse(['ok' => $this->lockdown->lift($uid, $this->uid(), $now)]);
		}
		// an administrator locking down the own account keeps the current session; for others every session goes
		$r = $this->lockdown->lock($uid, $this->uid(), null, $now);
		return new JSONResponse($r, $r['ok'] ? Http::STATUS_OK : Http::STATUS_CONFLICT);
	}
}
