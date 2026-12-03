<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * Lockdown (panic button, 0.4.0): for one account freezes writes, revokes app passwords and login sessions (except the current one),
 * disables the public links (and records them so the owner can re-create them), notifies the admins and opens an incident.
 */
class LockdownService {
	public function __construct(
		private IDBConnection $db,
		private FreezeService $freeze,
		private IncidentService $incidents,
		private ShareGuard $links,
		private AlertService $alerts,
		private Config $config,
		private ChainService $chain,
		private IManager $shares,
		private IRootFolder $root,
		private LoggerInterface $logger,
	) {
	}

	private function tokens(): \OC\Authentication\Token\IProvider {
		return \OCP\Server::get(\OC\Authentication\Token\IProvider::class);
	}

	/** @return list<\OCP\Authentication\Token\IToken> sessions and app passwords of an account */
	private function listTokens(string $uid): array {
		return array_values(array_filter($this->tokens()->getTokenByUser($uid), fn ($t) => in_array($t->getType(), [0, 1], true)));
	}

	public function active(string $uid): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_lockdown')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->isNull('lifted'))->orderBy('id', 'DESC')->setMaxResults(1);
		$r = $q->executeQuery()->fetch();
		return $r ? $this->shape($r) : null;
	}

	/** @return list<array> */
	public function allActive(): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_lockdown')->where($q->expr()->isNull('lifted'))->orderBy('started', 'DESC');
		return array_map(fn ($r) => $this->shape($r), $q->executeQuery()->fetchAll());
	}

	/** the last lockdown of an account (active or lifted), with the links it disabled */
	public function last(string $uid): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_lockdown')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->orderBy('id', 'DESC')->setMaxResults(1);
		$r = $q->executeQuery()->fetch();
		return $r ? $this->shape($r) : null;
	}

	private function shape(array $r): array {
		return ['id' => (int)$r['id'], 'uid' => (string)$r['uid'], 'started' => (int)$r['started'], 'by' => (string)$r['by_who'], 'lifted' => $r['lifted'] === null ? null : (int)$r['lifted'], 'liftedBy' => $r['lifted_by'],
			'tokens' => (int)$r['tokens'], 'links' => json_decode((string)$r['shares'], true) ?: [], 'incident' => $r['incident_id'] === null ? null : (int)$r['incident_id']];
	}

	/** what a lockdown would do right now (for the confirmation dialog) */
	public function preview(string $uid, ?int $keepToken): array {
		$t = array_filter($this->listTokens($uid), fn ($x) => $x->getId() !== $keepToken);
		$apps = count(array_filter($t, fn ($x) => $x->getType() === 1));
		return ['sessions' => count($t) - $apps, 'appPasswords' => $apps, 'links' => count($this->links->links($uid)), 'active' => $this->active($uid) !== null];
	}

	/** @return array{ok:bool,error?:string,tokens?:int,links?:int,incident?:int} */
	public function lock(string $uid, string $by, ?int $keepToken, int $now): array {
		if ($this->active($uid) !== null) {
			return ['ok' => false, 'error' => 'already'];
		}
		// 1. writes frozen for the whole account (reads stay possible: the owner must still reach the files)
		$this->freeze->freeze($uid, null, 'lockdown', 100, $now, $by);
		// 2. sessions and app passwords
		$n = 0;
		foreach ($this->listTokens($uid) as $t) {
			if ($t->getId() === $keepToken) {
				continue;
			}
			try {
				$this->tokens()->invalidateTokenById($uid, $t->getId());
				$n++;
			} catch (\Throwable $e) {
				$this->logger->warning('Rewind lockdown: token not revoked: ' . $e->getMessage(), ['app' => 'rewind']);
			}
		}
		// 3. public links: recorded first, then removed
		$links = $this->links->links($uid);
		$revoked = $this->links->revoke(array_map(fn ($l) => $l['id'], $links));
		$rec = array_map(fn ($l) => ['fileId' => $l['fileId'], 'path' => $l['path'], 'permissions' => $l['permissions'], 'expiration' => $l['expiration'], 'password' => $l['password'], 'label' => $l['label'], 'type' => $l['type'], 'recreated' => false], $links);
		// 4. incident with a timeline entry
		$inc = $this->incidents->raise($uid, '', $now, 100, ['lockdown'], 'frozen');
		$q = $this->db->getQueryBuilder();
		$q->insert('rw_lockdown')->values(['uid' => $q->createNamedParameter($uid), 'started' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'by_who' => $q->createNamedParameter(mb_substr($by, 0, 64)),
			'tokens' => $q->createNamedParameter($n, IQueryBuilder::PARAM_INT), 'shares' => $q->createNamedParameter(json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)), 'incident_id' => $q->createNamedParameter($inc, IQueryBuilder::PARAM_INT)])->executeStatement();
		$this->chain->record('lockdown', $uid, (string)$inc, ['by' => $by, 'tokens' => $n, 'links' => $revoked], $now);
		// 5. admins
		$this->alerts->lockdown($uid, $by, true, $inc, (string)$this->config->get('email'));
		return ['ok' => true, 'tokens' => $n, 'links' => $revoked, 'incident' => $inc];
	}

	public function lift(string $uid, string $by, int $now): bool {
		$l = $this->active($uid);
		if ($l === null) {
			return false;
		}
		$this->freeze->release($uid, $now);
		$q = $this->db->getQueryBuilder();
		$q->update('rw_lockdown')->set('lifted', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))->set('lifted_by', $q->createNamedParameter(mb_substr($by, 0, 64)))
			->where($q->expr()->eq('id', $q->createNamedParameter($l['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
		if ($l['incident'] !== null) {
			$this->incidents->setStatus($l['incident'], 'dismissed');
		}
		$this->chain->record('lockdown_lifted', $uid, (string)$l['id'], ['by' => $by], $now);
		$this->alerts->lockdown($uid, $by, false, (int)($l['incident'] ?? 0), '');
		return true;
	}

	/** the owner re-creates the links that the lockdown disabled (without password only: a new password must be chosen by the owner) */
	public function recreate(string $uid, int $now): array {
		$l = $this->last($uid);
		if ($l === null || $l['lifted'] === null) {
			return ['created' => 0, 'skipped' => 0, 'error' => 'locked'];
		}
		$folder = $this->root->getUserFolder($uid);
		$created = 0;
		$skipped = 0;
		$rec = $l['links'];
		foreach ($rec as $i => $x) {
			if ($x['recreated'] || $x['password']) {
				$skipped += $x['recreated'] ? 0 : 1;
				continue;
			}
			try {
				$node = isset($x['fileId']) ? ($folder->getById((int)$x['fileId'])[0] ?? null) : null;
				$node ??= $folder->get(ltrim((string)$x['path'], '/'));
				$s = $this->shares->newShare();
				$s->setNode($node)->setShareType(IShare::TYPE_LINK)->setSharedBy($uid)->setPermissions((int)$x['permissions'])->setLabel((string)$x['label']);
				$exp = $x['expiration'] !== null ? new \DateTime((string)$x['expiration']) : null;
				if ($exp === null || $exp->getTimestamp() < $now) {
					$exp = (new \DateTime())->setTimestamp($now + 30 * 86400); // never again without an end date
				}
				$s->setExpirationDate($exp);
				$this->shares->createShare($s);
				$rec[$i]['recreated'] = true;
				$created++;
			} catch (\Throwable $e) {
				$this->logger->warning('Rewind: link not re-created: ' . $e->getMessage(), ['app' => 'rewind']);
				$skipped++;
			}
		}
		$q = $this->db->getQueryBuilder();
		$q->update('rw_lockdown')->set('shares', $q->createNamedParameter(json_encode($rec, JSON_UNESCAPED_SLASHES)))->where($q->expr()->eq('id', $q->createNamedParameter($l['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
		return ['created' => $created, 'skipped' => $skipped];
	}
}
