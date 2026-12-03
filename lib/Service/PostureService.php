<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Rewind\Domain\Coverage;
use OCA\Rewind\Domain\Posture;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/** Collects the facts for Domain\Posture (shield settings plus what can be read safely about the instance or an account), keeps the daily history. */
class PostureService {
	private const MAX_USERS = 400;

	public function __construct(
		private Config $config,
		private CoverageService $coverage,
		private FreezeService $freeze,
		private IncidentService $incidents,
		private DrillService $drill,
		private ShareGuard $links,
		private LockdownService $lockdown,
		private IDBConnection $db,
		private IAppConfig $app,
		private IGroupManager $groups,
		private IUserManager $users,
		private LoggerInterface $logger,
	) {
	}

	/** @return array{score:int,grade:string,scope:string,capped:bool,confidence:float,checks:list<array>,trend:array,generated:int} */
	public function assess(?string $uid, int $now): array {
		$r = Posture::assess($uid === null ? $this->instanceFacts($now) : $this->userFacts($uid, $now), $uid === null ? Posture::INSTANCE : Posture::USER);
		$r['trend'] = Posture::trend($this->history($uid, 60));
		$r['generated'] = $now;
		$r['actions'] = $this->actions($uid, $r['checks']);
		return $r;
	}

	/** extra one-click actions per check (besides the "setting" fixes of the domain class) */
	private function actions(?string $uid, array $checks): array {
		$a = [];
		foreach ($checks as $c) {
			if ($c['status'] === 'ok' || $c['status'] === 'na') {
				continue;
			}
			match ($c['id']) {
				'app_passwords' => $a[$c['id']] = 'stale_tokens',
				'public_links' => $uid !== null ? $a[$c['id']] = 'links_expire' : null,
				'drill' => $a[$c['id']] = 'run_drill',
				'journal_integrity' => $a[$c['id']] = 'verify',
				default => null,
			};
		}
		return $a;
	}

	private function cronMode(): ?string {
		try {
			$m = $this->app->getValueString('core', 'backgroundjobs_mode', 'ajax');
		} catch (\Throwable) {
			$m = 'ajax';
		}
		return in_array($m, ['cron', 'webcron', 'ajax'], true) ? $m : null;
	}

	/** token facts of an account: list of {ageDays,lastUsedDays} of its app passwords */
	private function appPasswords(string $uid, int $now): array {
		$out = [];
		try {
			foreach (\OCP\Server::get(\OC\Authentication\Token\IProvider::class)->getTokenByUser($uid) as $t) {
				if ($t->getType() !== 1) {
					continue;
				}
				$last = method_exists($t, 'getLastActivity') ? (int)$t->getLastActivity() : (int)$t->getLastCheck();
				$out[] = $last <= 0 ? ['ageDays' => 31, 'lastUsedDays' => null] : ['ageDays' => max(0, intdiv($now - $last, 86400)), 'lastUsedDays' => max(0, intdiv($now - $last, 86400))];
			}
		} catch (\Throwable $e) {
			return [];
		}
		return $out;
	}

	private function twofactor(IUser $u): ?bool {
		try {
			$reg = \OCP\Server::get(\OCP\Authentication\TwoFactorAuth\IRegistry::class);
			foreach ($reg->getProviderStates($u) as $id => $on) {
				if ($on && $id !== 'backup_codes') {
					return true;
				}
			}
			return false;
		} catch (\Throwable) {
			return null;
		}
	}

	private function instanceFacts(int $now): array {
		$c = $this->config->all();
		$cov = $this->coverage->report($now, 200);
		$files = 0;
		$withHist = 0;
		foreach ($cov['users'] ?? [] as $u) {
			$files += $u['files'];
			$withHist += (int)round($u['files'] * ($u['pct'] ?? 0) / 100);
		}
		$drills = $this->drill->latestAll();
		$lastDrill = null;
		if ($drills === []) {
			$lastDrill = ['ageDays' => null, 'ok' => false];
		} else {
			$oldest = min(array_map(fn ($d) => $d['ts'], $drills));
			$lastDrill = ['ageDays' => intdiv($now - $oldest, 86400), 'ok' => count(array_filter($drills, fn ($d) => $d['level'] === 'bad')) === 0];
		}
		// 2FA and app passwords: look at the accounts that logged in (capped, an installation with thousands of users gets a sample)
		$with = 0;
		$total = 0;
		$tokens = [];
		$this->users->callForSeenUsers(function (IUser $u) use (&$with, &$total, &$tokens, $now): bool {
			$total++;
			$t = $this->twofactor($u);
			if ($t === true) {
				$with++;
			}
			if ($total <= 150) {
				$tokens = array_merge($tokens, $this->appPasswords($u->getUID(), $now));
			}
			return $total < self::MAX_USERS;
		});
		$admins = $this->groups->get('admin');
		$open = array_filter($this->incidents->list(null, 200), fn ($i) => in_array($i['status'], ['open', 'frozen'], true));
		$frozen = array_unique(array_map(fn ($f) => $f['uid'], $this->freeze->all()));
		return [
			'shieldMode' => !$c['enabled'] ? 'off' : ['observe' => 'warn', 'client' => 'freeze_device', 'user' => 'freeze_account'][$c['mode']],
			'decoysEnabled' => (bool)$c['canary'],
			'coverage' => ['versionsEnabled' => CoverageService::appEnabled(\OCP\Server::get(\OCP\App\IAppManager::class), 'files_versions'), 'trashEnabled' => CoverageService::appEnabled(\OCP\Server::get(\OCP\App\IAppManager::class), 'files_trashbin'),
				'retentionDays' => $cov['reachDays'] ?? 365, 'filesWithVersionsPct' => $files > 0 ? (int)round(100 * $withHist / $files) : null],
			'lastDrill' => $lastDrill, 'cronMode' => $this->cronMode(), 'alertEmailSet' => (string)$c['email'] !== '', 'webhookSet' => (string)$c['webhook_url'] !== '' || (string)$c['ntfy_topic'] !== '',
			'twofactorPct' => $total > 0 ? (int)round(100 * $with / $total) : null, 'appPasswords' => $tokens,
			'adminCount' => $admins === null ? null : count($admins->getUsers()), 'publicLinks' => $this->links->stats(null),
			'incidentsOpen' => count($open), 'frozenAccounts' => count($frozen), 'lockdownActive' => $this->lockdown->allActive() !== [], 'journalIntegrity' => $this->app->getValueString(Config::APP, 'chain_state', 'unknown', true),
		];
	}

	private function userFacts(string $uid, int $now): array {
		$u = $this->users->get($uid);
		$tf = $u === null ? null : $this->twofactor($u);
		$cov = null;
		try {
			foreach ($this->coverage->report($now, 500)['users'] ?? [] as $row) {
				if ($row['uid'] === $uid) {
					$cov = $row;
				}
			}
		} catch (\Throwable) {
		}
		$open = $this->incidents->list($uid, 30);
		return [
			'coverage' => ['versionsEnabled' => CoverageService::appEnabled(\OCP\Server::get(\OCP\App\IAppManager::class), 'files_versions'), 'filesWithVersionsPct' => $cov['pct'] ?? null],
			'twofactorPct' => $tf === null ? null : ($tf ? 100 : 0), 'appPasswords' => $this->appPasswords($uid, $now), 'publicLinks' => $this->links->stats($uid),
			'incidentsOpen' => count(array_filter($open, fn ($i) => in_array($i['status'], ['open', 'frozen'], true))),
		];
	}

	/** @return list<array{ts:int,score:int}> */
	public function history(?string $uid, int $days): array {
		$q = $this->db->getQueryBuilder();
		$q->select('day', 'score')->from('rw_posture')->where($q->expr()->eq('uid', $q->createNamedParameter($uid ?? '')))->orderBy('day', 'DESC')->setMaxResults($days);
		return array_reverse(array_map(fn ($r) => ['ts' => (int)$r['day'], 'score' => (int)$r['score']], $q->executeQuery()->fetchAll()));
	}

	/** one snapshot per account and day (insert or update today's) */
	public function snapshot(?string $uid, int $now, ?int $score = null): int {
		$score ??= $this->assess($uid, $now)['score'];
		$day = intdiv($now, 86400) * 86400;
		$q = $this->db->getQueryBuilder();
		$q->update('rw_posture')->set('score', $q->createNamedParameter($score, IQueryBuilder::PARAM_INT))->where($q->expr()->eq('uid', $q->createNamedParameter($uid ?? '')))->andWhere($q->expr()->eq('day', $q->createNamedParameter($day, IQueryBuilder::PARAM_INT)));
		if ($q->executeStatement() === 0) {
			$i = $this->db->getQueryBuilder();
			try {
				$i->insert('rw_posture')->values(['uid' => $i->createNamedParameter($uid ?? ''), 'day' => $i->createNamedParameter($day, IQueryBuilder::PARAM_INT), 'score' => $i->createNamedParameter($score, IQueryBuilder::PARAM_INT)])->executeStatement();
			} catch (\Throwable $e) {
				// parallel job inserted it first
			}
		}
		$d = $this->db->getQueryBuilder();
		$d->delete('rw_posture')->where($d->expr()->lt('day', $d->createNamedParameter($now - 400 * 86400, IQueryBuilder::PARAM_INT)))->executeStatement();
		return $score;
	}

	public function allAccountsForSnapshot(): array {
		$out = [];
		$this->users->callForSeenUsers(function (IUser $u) use (&$out): bool {
			$out[] = $u->getUID();
			return count($out) < self::MAX_USERS;
		});
		return $out;
	}
}
