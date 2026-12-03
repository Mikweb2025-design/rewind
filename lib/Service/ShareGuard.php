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

/** Public link shares of an account: list, summarise and revoke (lockdown, data theft guard). */
class ShareGuard {
	public function __construct(private IDBConnection $db, private IManager $shares, private LoggerInterface $logger, private IRootFolder $root) {
	}

	/** @return list<array{id:int,fileId:int,path:string,permissions:int,expiration:?string,password:bool,label:string,stime:int,type:string}> */
	public function links(string $uid, int $since = 0): array {
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'file_source', 'file_target', 'permissions', 'expiration', 'password', 'label', 'stime', 'item_type')->from('share')
			->where($q->expr()->eq('share_type', $q->createNamedParameter(IShare::TYPE_LINK, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->eq('uid_initiator', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->gte('stime', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))->orderBy('id', 'DESC')->setMaxResults(2000);
		$uf = null;
		$path = function (array $r) use ($uid, &$uf): string {
			// file_target is relative to the recipient (just the name for a link): the real path comes from the file
			try {
				$uf ??= $this->root->getUserFolder($uid);
				$n = $uf->getById((int)$r['file_source'])[0] ?? null;
				return $n === null ? (string)$r['file_target'] : '/' . ltrim((string)$uf->getRelativePath($n->getPath()), '/');
			} catch (\Throwable) {
				return (string)$r['file_target'];
			}
		};
		return array_map(fn ($r) => ['id' => (int)$r['id'], 'fileId' => (int)$r['file_source'], 'path' => $path($r), 'permissions' => (int)$r['permissions'], 'expiration' => $r['expiration'] === null ? null : (string)$r['expiration'],
			'password' => $r['password'] !== null && $r['password'] !== '', 'label' => (string)($r['label'] ?? ''), 'stime' => (int)$r['stime'], 'type' => (string)$r['item_type']], $q->executeQuery()->fetchAll());
	}

	/** link counts of an account or of everybody (posture): total, without password, without expiry */
	public function stats(?string $uid): array {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->count('*'))->from('share')->where($q->expr()->eq('share_type', $q->createNamedParameter(IShare::TYPE_LINK, IQueryBuilder::PARAM_INT)));
		if ($uid !== null) {
			$q->andWhere($q->expr()->eq('uid_initiator', $q->createNamedParameter($uid)));
		}
		$total = (int)$q->executeQuery()->fetchOne();
		$nop = clone $q;
		$nop->andWhere($q->expr()->orX($q->expr()->isNull('password'), $q->expr()->eq('password', $q->createNamedParameter(''))));
		$noe = clone $q;
		$noe->andWhere($q->expr()->isNull('expiration'));
		return ['total' => $total, 'noPassword' => (int)$nop->executeQuery()->fetchOne(), 'noExpiry' => (int)$noe->executeQuery()->fetchOne()];
	}

	/** @param list<int> $ids */
	public function revoke(array $ids): int {
		$n = 0;
		foreach ($ids as $id) {
			try {
				$this->shares->deleteShare($this->shares->getShareById('ocinternal:' . $id));
				$n++;
			} catch (\Throwable $e) {
				$this->logger->warning('Rewind: link share ' . $id . ' not revoked: ' . $e->getMessage(), ['app' => 'rewind']);
			}
		}
		return $n;
	}
}
