<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Controller;

use OCA\Rewind\AppInfo\Application;
use OCA\Rewind\Domain\Radar;
use OCA\Rewind\Domain\ReportBundle;
use OCA\Rewind\Service\ChainService;
use OCA\Rewind\Service\Config;
use OCA\Rewind\Service\FreezeService;
use OCA\Rewind\Service\IncidentService;
use OCA\Rewind\Service\Journal;
use OCA\Rewind\Service\LockdownService;
use OCA\Rewind\Service\PostureService;
use OCA\Rewind\Service\ReportService;
use OCA\Rewind\Service\ShareGuard;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;

/** Security Center for every account: score, radar, lockdown, forensic export. */
class SecurityController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private ISession $sess,
		private ITimeFactory $time,
		private IGroupManager $groups,
		private PostureService $posture,
		private Journal $journal,
		private Config $config,
		private LockdownService $lockdown,
		private IncidentService $incidents,
		private FreezeService $freeze,
		private ReportService $report,
		private ChainService $chain,
		private ShareGuard $links,
		private IAppManager $apps,
		private IURLGenerator $urls,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return $this->session->getUser()?->getUID() ?? throw new \RuntimeException('no user');
	}

	private function isAdmin(): bool {
		return $this->groups->isAdmin($this->uid());
	}

	/** token id of the current login session (kept by a lockdown of the own account) */
	private function currentToken(): ?int {
		try {
			return \OCP\Server::get(\OC\Authentication\Token\IProvider::class)->getToken($this->sess->getId())->getId();
		} catch (\Throwable) {
			return null;
		}
	}

	/** score of this account; admins can ask for the instance score */
	#[NoAdminRequired]
	public function posture(string $scope = 'user'): JSONResponse {
		$now = $this->time->getTime();
		$instance = $scope === 'instance' && $this->isAdmin();
		$r = $this->posture->assess($instance ? null : $this->uid(), $now);
		$this->posture->snapshot($instance ? null : $this->uid(), $now, $r['score']);
		return new JSONResponse($r + ['admin' => $this->isAdmin(), 'lockdown' => $this->lockdown->active($this->uid()), 'lastLockdown' => $this->lockdown->last($this->uid())]);
	}

	/** one click fixes of the user scope */
	#[NoAdminRequired]
	public function postureFix(string $id): JSONResponse {
		$uid = $this->uid();
		$now = $this->time->getTime();
		switch ($id) {
			case 'stale_tokens':
				$n = 0;
				$prov = \OCP\Server::get(\OC\Authentication\Token\IProvider::class);
				$cur = $this->currentToken();
				foreach ($prov->getTokenByUser($uid) as $t) {
					$last = method_exists($t, 'getLastActivity') ? (int)$t->getLastActivity() : (int)$t->getLastCheck();
					if ($t->getType() === 1 && $t->getId() !== $cur && ($last <= 0 || $last < $now - 90 * 86400)) {
						$prov->invalidateTokenById($uid, $t->getId());
						$n++;
					}
				}
				return new JSONResponse(['ok' => true, 'revoked' => $n]);
			case 'links_expire':
				$n = 0;
				foreach ($this->links->links($uid) as $l) {
					if ($l['expiration'] === null) {
						try {
							$s = \OCP\Server::get(\OCP\Share\IManager::class)->getShareById('ocinternal:' . $l['id']);
							$s->setExpirationDate((new \DateTime())->setTimestamp($now + 30 * 86400));
							\OCP\Server::get(\OCP\Share\IManager::class)->updateShare($s);
							$n++;
						} catch (\Throwable) {
						}
					}
				}
				return new JSONResponse(['ok' => true, 'updated' => $n]);
		}
		return new JSONResponse(['error' => 'unknown'], Http::STATUS_BAD_REQUEST);
	}

	/** live radar: the last minutes of file activity per device. scope "all" (admins) shows every account without file names */
	#[NoAdminRequired]
	public function radar(int $after = 0, string $scope = 'me'): JSONResponse {
		$now = $this->time->getTime();
		$all = $scope === 'all' && $this->isAdmin();
		$since = $now - 3600;
		$rows = $this->journal->radar($all ? null : $this->uid(), $since, 800);
		$frozen = [];
		foreach ($all ? $this->freeze->all() : $this->freeze->active($this->uid()) as $f) {
			$frozen[($f['uid'] ?? $this->uid()) . '|' . ($f['client'] ?? '')] = true;
		}
		$r = Radar::build($rows, $now, !$all, $frozen, $after);
		$inc = [];
		foreach ($this->incidents->list($all ? null : $this->uid(), 20) as $i) {
			if (in_array($i['status'], ['open', 'frozen'], true)) {
				$inc[] = ['id' => $i['id'], 'uid' => $i['uid'], 'client' => $i['client'], 'score' => $i['score'], 'status' => $i['status']];
			}
		}
		return new JSONResponse($r + ['now' => $now, 'since' => $since, 'incidents' => $inc, 'frozen' => $this->freeze->active($this->uid()) !== [], 'all' => $all]);
	}

	#[NoAdminRequired]
	public function lockdownPreview(): JSONResponse {
		return new JSONResponse($this->lockdown->preview($this->uid(), $this->currentToken()));
	}

	/** the panic button for the own account (confirmed in the dialog) */
	#[NoAdminRequired]
	public function lockdownRun(): JSONResponse {
		$uid = $this->uid();
		$r = $this->lockdown->lock($uid, $uid, $this->currentToken(), $this->time->getTime());
		return new JSONResponse($r, $r['ok'] ? Http::STATUS_OK : Http::STATUS_CONFLICT);
	}

	#[NoAdminRequired]
	public function lockdownRecreate(): JSONResponse {
		return new JSONResponse($this->lockdown->recreate($this->uid(), $this->time->getTime()));
	}

	/** forensic export of an incident: format json (download) or html (print / save as PDF) */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function export(int $id, string $format = 'html'): Http\Response {
		$i = $this->incidents->find($id);
		if ($i === null || ($i['uid'] !== $this->uid() && !$this->isAdmin())) {
			return new JSONResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		return self::bundleResponse($this->bundle($i), $format, 'rewind-incident-' . $id);
	}

	private function bundle(array $incident): array {
		$now = $this->time->getTime();
		$this->chain->seal($now, true);
		$rep = $this->report->build($incident, $now);
		$proof = $this->chain->proof($incident['uid'], $incident['started'] - 600, max($incident['lastSeen'], $now), $now);
		$meta = ['generated' => $now, 'version' => $this->apps->getAppVersion(Application::APP_ID), 'instance' => $this->urls->getBaseUrl(), 'generatedBy' => $this->uid()];
		return ReportBundle::build($rep, $proof, $meta, $this->chain->secret());
	}

	public static function bundleResponse(array $b, string $format, string $name): Http\Response {
		if ($format === 'json') {
			return new \OCP\AppFramework\Http\DataDownloadResponse($b['json'], $name . '.json', 'application/json');
		}
		$r = new DataDisplayResponse($b['html'], Http::STATUS_OK, ['Content-Type' => 'text/html; charset=utf-8']);
		$p = new \OCP\AppFramework\Http\ContentSecurityPolicy();
		$p->allowInlineStyle(true);
		$r->setContentSecurityPolicy($p);
		return $r;
	}
}
