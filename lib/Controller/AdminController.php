<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Controller;

use OCA\Rewind\AppInfo\Application;
use OCA\Rewind\Domain\Canary;
use OCA\Rewind\Service\AlertService;
use OCA\Rewind\Service\CanaryService;
use OCA\Rewind\Service\ChainService;
use OCA\Rewind\Service\ChannelService;
use OCA\Rewind\Service\LockdownService;
use OCA\Rewind\Service\Config;
use OCA\Rewind\Service\CoverageService;
use OCA\Rewind\Service\DrillService;
use OCA\Rewind\Service\FreezeService;
use OCA\Rewind\Service\IncidentService;
use OCA\Rewind\Service\RewindService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\IUserSession;

/** Admin only (no NoAdminRequired attribute). */
class AdminController extends Controller {
	public function __construct(IRequest $request, private Config $config, private IncidentService $incidents, private FreezeService $freeze, private AlertService $alerts,
		private IUserSession $session, private ITimeFactory $time, private IAppManager $apps,
		private CanaryService $canary, private CoverageService $coverage, private DrillService $drill, private LockdownService $lockdown, private ChannelService $channels, private ChainService $chain) {
		parent::__construct(Application::APP_ID, $request);
	}

	public function get(): JSONResponse {
		return new JSONResponse(['config' => $this->config->all(false), 'channels' => ['configured' => $this->channels->configured(), 'stats' => $this->channels->stats()], 'chain' => ['started' => $this->config->get('chain_started') ?: null, 'anchor' => $this->chain->lastAnchor()], 'lockdowns' => $this->lockdown->allActive(), 'checks' => [
			'versions' => CoverageService::appEnabled($this->apps, 'files_versions'), 'trashbin' => CoverageService::appEnabled($this->apps, 'files_trashbin'), 'api' => RewindService::available(),
		], 'frozen' => $this->freeze->all(), 'incidents' => $this->incidents->list(null, 30),
			'canary' => ['names' => Canary::NAMES, 'stats' => $this->canary->stats(), 'mine' => $this->canary->list($this->session->getUser()?->getUID() ?? '')]]);
	}

	public function coverage(): JSONResponse {
		return new JSONResponse($this->coverage->report($this->time->getTime()));
	}

	/** place the missing decoys of every account now (otherwise the background job does it every 3 hours) */
	public function canaries(): JSONResponse {
		return new JSONResponse($this->canary->ensureAll());
	}

	public function save(): JSONResponse {
		$bad = $this->config->save($this->request->getParams());
		return new JSONResponse(['config' => $this->config->all(false), 'bad' => $bad], $bad === [] ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST);
	}

	public function incidents(): JSONResponse {
		return new JSONResponse(['incidents' => $this->incidents->list(null, 100)]);
	}

	public function unfreeze(string $uid): JSONResponse {
		$now = $this->time->getTime();
		// the admin lifts a lockdown (the account owner cannot)
		$this->lockdown->lift($uid, $this->session->getUser()?->getUID() ?? 'admin', $now);
		return new JSONResponse(['released' => $this->freeze->release($uid, $now)]);
	}

	public function test(): JSONResponse {
		$email = (string)$this->config->get('email');
		if ($email === '') {
			return new JSONResponse(['error' => 'no_email'], Http::STATUS_BAD_REQUEST);
		}
		$this->alerts->mail($email, $this->session->getUser()?->getUID() ?? 'test', 0, 99, true);
		return new JSONResponse(['ok' => true]);
	}

	/** latest restore drill of every account */
	public function drills(): JSONResponse {
		return new JSONResponse(['drills' => $this->drill->latestAll()]);
	}

	/** run the restore drill for every watched account now (read only; capped, the weekly job does the rest) */
	public function drillAll(): JSONResponse {
		@set_time_limit(0);
		$now = $this->time->getTime();
		$n = 0;
		foreach (array_slice($this->drill->accounts(), 0, 50) as $uid) {
			$this->drill->run($uid, $now);
			$n++;
		}
		return new JSONResponse(['accounts' => $n, 'drills' => $this->drill->latestAll()]);
	}
}
