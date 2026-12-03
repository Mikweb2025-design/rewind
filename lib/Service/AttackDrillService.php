<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Rewind\Domain\AttackDrill;
use OCA\Rewind\Listener\FileEventListener;
use OCA\Rewind\Storage\FreezeWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Attack drill ("Test my shield"): a harmless ransomware attack inside the sandbox folder /Rewind-Drill/ of the administrator's own account,
 * written through the normal file API so the real shield reacts. Phases (one request each, so the freeze applies to the next one like in
 * real life): setup, attack (a few files per call), restore, verify, cleanup. Nothing outside the sandbox is ever touched.
 */
class AttackDrillService {
	public function __construct(
		private IDBConnection $db,
		private IRootFolder $root,
		private IAppConfig $app,
		private Config $config,
		private FreezeService $freeze,
		private IncidentService $incidents,
		private RewindService $rewind,
		private LockdownService $lockdown,
		private ChainService $chain,
		private LoggerInterface $logger,
	) {
	}

	/** @return array{ok:bool,error?:string,id?:int,nonce?:string} */
	public function start(string $uid, int $now): array {
		if (!$this->config->get('enabled')) {
			return ['ok' => false, 'error' => 'off'];
		}
		if ($this->freeze->active($uid) !== [] || $this->lockdown->active($uid) !== null) {
			return ['ok' => false, 'error' => 'frozen'];
		}
		if (array_filter($this->incidents->list($uid, 20), fn ($i) => in_array($i['status'], ['open', 'frozen'], true)) !== []) {
			return ['ok' => false, 'error' => 'incident_open'];
		}
		// an abandoned drill (browser closed) is cleaned up first
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'started')->from('rw_adrill')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('status', $q->createNamedParameter('running')));
		foreach ($q->executeQuery()->fetchAll() as $r) {
			if ((int)$r['started'] > $now - 120) {
				return ['ok' => false, 'error' => 'running'];
			}
			$this->abort((int)$r['id'], $uid, $now);
		}
		$nonce = bin2hex(random_bytes(16));
		$this->app->setValueString(Config::APP, 'drill_nonce', $nonce . ':' . ($now + 900), true);
		$st = ['phase' => 'setup', 'idx' => 0, 'folder' => '', 'files' => [], 'mode' => $this->config->get('mode'), 'blocked' => null, 'detectMs' => null, 'freezeMs' => null, 'incident' => null, 'encrypted' => 0, 'step' => 0];
		$i = $this->db->getQueryBuilder();
		$i->insert('rw_adrill')->values(['uid' => $i->createNamedParameter($uid), 'started' => $i->createNamedParameter($now, IQueryBuilder::PARAM_INT), 'nonce' => $i->createNamedParameter($nonce), 'state' => $i->createNamedParameter(json_encode($st))])->executeStatement();
		return ['ok' => true, 'id' => (int)$i->getLastInsertId(), 'nonce' => $nonce];
	}

	private function load(int $id, string $uid): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_adrill')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		$r = $q->executeQuery()->fetch();
		return $r ? ['row' => $r, 'st' => json_decode((string)$r['state'], true) ?: []] : null;
	}

	private function save(int $id, array $st, ?string $status = null, ?array $result = null, ?int $finished = null): void {
		$q = $this->db->getQueryBuilder();
		$q->update('rw_adrill')->set('state', $q->createNamedParameter(json_encode($st, JSON_INVALID_UTF8_SUBSTITUTE)));
		if ($status !== null) {
			$q->set('status', $q->createNamedParameter($status));
		}
		if ($result !== null) {
			$q->set('result', $q->createNamedParameter(json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE)));
		}
		if ($finished !== null) {
			$q->set('finished', $q->createNamedParameter($finished, IQueryBuilder::PARAM_INT));
		}
		$q->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** one phase / chunk. Returns the progress for the animation; "done" carries the final result. */
	public function step(int $id, string $uid, int $now): array {
		$l = $this->load($id, $uid);
		if ($l === null || $l['row']['status'] !== 'running') {
			return ['ok' => false, 'error' => 'unknown'];
		}
		$st = $l['st'];
		$st['step'] = ($st['step'] ?? 0) + 1;
		try {
			match ($st['phase']) {
				'setup' => $this->setup($uid, $st, $now),
				'attack' => $this->attack($uid, $st),
				'restore' => $this->restore($uid, $st),
				'verify' => $this->verify($uid, $st),
				'cleanup' => $this->finish($id, $uid, $st, $now),
				default => throw new \RuntimeException('phase'),
			};
		} catch (\Throwable $e) {
			$this->logger->warning('Rewind attack drill: ' . $e->getMessage(), ['app' => 'rewind']);
			$st['error'] = mb_substr($e->getMessage(), 0, 160);
			$st['phase'] = 'cleanup';
		}
		if (($st['phase'] ?? '') === 'done') {
			return ['ok' => true, 'done' => true] + $this->publicState($st);
		}
		$this->save($id, $st);
		return ['ok' => true, 'done' => false] + $this->publicState($st);
	}

	private function publicState(array $st): array {
		return ['phase' => $st['phase'], 'encrypted' => $st['encrypted'] ?? 0, 'total' => AttackDrill::FILES, 'detectMs' => $st['detectMs'] ?? null, 'freezeMs' => $st['freezeMs'] ?? null, 'blocked' => $st['blocked'] ?? null,
			'mode' => $st['mode'] ?? null, 'restored' => $st['restored'] ?? null, 'result' => $st['result'] ?? null, 'error' => $st['error'] ?? null];
	}

	private function sandbox(string $uid, array $st, bool $create = false): ?Folder {
		$uf = $this->root->getUserFolder($uid);
		$path = (string)$st['folder'];
		if (!AttackDrill::insideSandbox($path)) {
			throw new \RuntimeException('outside sandbox');
		}
		if (!$uf->nodeExists(ltrim($path, '/'))) {
			if (!$create) {
				return null;
			}
			if (!$uf->nodeExists(AttackDrill::FOLDER)) {
				$uf->newFolder(AttackDrill::FOLDER);
			}
			$uf->newFolder(ltrim($path, '/'));
		}
		$n = $uf->get(ltrim($path, '/'));
		return $n instanceof Folder ? $n : null;
	}

	private function setup(string $uid, array &$st, int $now): void {
		$st['folder'] = '/' . AttackDrill::FOLDER . '/run-' . $now;
		$dir = $this->sandbox($uid, $st, true) ?? throw new \RuntimeException('no sandbox');
		$files = [];
		foreach (AttackDrill::sampleFiles() as $f) {
			$node = $dir->newFile($f['name'], $f['content']);
			$node->touch($now - 7200); // an older modification time: the overwrite then keeps the original as a version
			$files[$f['name']] = hash('sha256', $f['content']);
		}
		$st['files'] = $files;
		$st['t'] = time(); // the rewind goes back to this second
		$st['phase'] = 'attack';
	}

	private function attack(string $uid, array &$st): void {
		$dir = $this->sandbox($uid, $st) ?? throw new \RuntimeException('no sandbox');
		// a real attack lasts several requests: wait for the next second so everything it does is "after" the moment to go back to
		while (time() <= (int)$st['t']) {
			usleep(100000);
		}
		if (!isset($st['t0'])) {
			$st['t0'] = microtime(true);
		}
		$plan = AttackDrill::plan();
		$names = array_keys($st['files']);
		$frozenNow = $this->freeze->active($uid) !== [];
		$done = 0;
		while ($done < AttackDrill::CHUNK && $st['idx'] < count($plan)) {
			$step = $plan[$st['idx']];
			$name = $names[$step['i']];
			try {
				if ($step['note']) {
					$dir->newFile(AttackDrill::NOTE_NAME, AttackDrill::NOTE_TEXT);
				}
				$node = $dir->get($name);
				if (!$node instanceof File) {
					throw new \RuntimeException('missing');
				}
				$enc = AttackDrill::encrypt('x', $st['files'][$name] . $name);
				if ($step['style'] === 'inplace') {
					$node->putContent($enc);
					$node->move($dir->getPath() . '/' . AttackDrill::lockedName($name));
				} else {
					$dir->newFile(AttackDrill::lockedName($name), $enc);
					$node->delete();
				}
				$st['encrypted']++;
			} catch (\OCP\Files\ForbiddenException|\OCP\Lock\LockedException $e) {
				// the frozen device cannot write any more: this is exactly what the shield should do
				$st['blocked'] = true;
				$st['phase'] = 'restore';
				$this->measure($uid, $st);
				return;
			}
			$st['idx']++;
			$done++;
			$this->measure($uid, $st);
		}
		if ($frozenNow && $st['blocked'] === null && $st['idx'] >= count($plan)) {
			$st['blocked'] = false; // frozen but every write went through
		}
		if ($st['idx'] >= count($plan)) {
			$st['phase'] = 'restore';
		}
	}

	/** reads the shield's reaction from the database: when did the incident and the freeze appear? */
	private function measure(string $uid, array &$st): void {
		$t0 = (float)$st['t0'];
		$ms = (int)round((microtime(true) - $t0) * 1000);
		if ($st['detectMs'] === null) {
			$q = $this->db->getQueryBuilder();
			$q->select('id')->from('rw_incident')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('client', $q->createNamedParameter(AttackDrill::CLIENT)))->andWhere($q->expr()->gte('last_seen', $q->createNamedParameter((int)$st['t'], IQueryBuilder::PARAM_INT)))->orderBy('id', 'DESC')->setMaxResults(1);
			$id = $q->executeQuery()->fetchOne();
			if ($id !== false) {
				$st['detectMs'] = $ms;
				$st['incident'] = (int)$id;
			}
		}
		if ($st['freezeMs'] === null) {
			$q = $this->db->getQueryBuilder();
			$q->select('id')->from('rw_freeze')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->gte('started', $q->createNamedParameter((int)$st['t'], IQueryBuilder::PARAM_INT)))->andWhere($q->expr()->neq('score', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))->setMaxResults(1);
			if ($q->executeQuery()->fetchOne() !== false) {
				$st['freezeMs'] = $ms;
			}
		}
	}

	private function restore(string $uid, array &$st): void {
		if (!AttackDrill::insideSandbox((string)$st['folder'])) {
			throw new \RuntimeException('outside sandbox');
		}
		$t = microtime(true);
		$r = $this->rewind->run($uid, (string)$st['folder'], (int)$st['t'], time(), $uid, $st['incident']);
		$st['restoreMs'] = (int)round((microtime(true) - $t) * 1000);
		$st['op'] = $r['op'];
		$st['opStatus'] = $r['status'];
		$st['failed'] = array_slice($r['failed'], 0, 6);
		$st['counts'] = $r['counts'];
		$st['phase'] = 'verify';
	}

	private function verify(string $uid, array &$st): void {
		$dir = $this->sandbox($uid, $st);
		$restored = 0;
		$extra = 0;
		$seen = [];
		if ($dir !== null) {
			foreach ($dir->getDirectoryListing() as $n) {
				$seen[$n->getName()] = $n;
			}
		}
		foreach ($st['files'] as $name => $hash) {
			$n = $seen[$name] ?? null;
			if ($n instanceof File && hash('sha256', (string)$n->getContent()) === $hash) {
				$restored++;
			}
			unset($seen[$name]);
		}
		// what the attack added (.locked copies, the note) must be gone from the folder
		$extra = count($seen);
		$st['restored'] = $restored;
		$st['extra'] = $extra;
		$st['phase'] = 'cleanup';
	}

	private function finish(int $id, string $uid, array &$st, int $now): void {
		$this->cleanup($uid, $st, $now);
		$m = ['mode' => $st['mode'], 'detectMs' => $st['detectMs'] ?? null, 'freezeMs' => $st['freezeMs'] ?? null, 'blocked' => $st['blocked'] ?? null, 'encrypted' => (int)($st['encrypted'] ?? 0), 'total' => AttackDrill::FILES,
			'restored' => (int)($st['restored'] ?? 0), 'restoreTotal' => count($st['files'] ?? []), 'exact' => ($st['restored'] ?? 0) === count($st['files'] ?? [0]) && ($st['extra'] ?? 1) === 0, 'extra' => (int)($st['extra'] ?? 0)];
		if (isset($st['error'])) {
			$m['restored'] = (int)($st['restored'] ?? 0);
			$m['exact'] = false;
		}
		$v = AttackDrill::verdict($m);
		$result = $m + ['verdict' => $v, 'restoreMs' => $st['restoreMs'] ?? null, 'error' => $st['error'] ?? null, 'folder' => $st['folder'], 'files' => array_keys($st['files'] ?? [])];
		$st['result'] = $result;
		$st['phase'] = 'done';
		$this->save($id, $st, isset($st['error']) ? 'failed' : 'done', $result, $now);
		$this->chain->record('attack_drill', $uid, (string)$id, ['level' => $v['level'], 'detectMs' => $m['detectMs'], 'freezeMs' => $m['freezeMs'], 'restored' => $m['restored'] . '/' . $m['restoreTotal'], 'mode' => $m['mode']], $now);
	}

	/** lift the drill's own freezes, delete the sandbox (nothing is journaled, the files are removed from the trash bin too) */
	private function cleanup(string $uid, array $st, int $now): void {
		$this->freeze->releaseClient($uid, AttackDrill::CLIENT, $now);
		if (isset($st['t'])) {
			$this->freeze->releaseSince($uid, (int)$st['t'], $now);
		}
		$this->app->setValueString(Config::APP, 'drill_nonce', '', true);
		[$mute, $bypass] = [Journal::$mute, FreezeWrapper::$bypass];
		Journal::$mute = true;
		FreezeWrapper::$bypass = true;
		try {
			$uf = $this->root->getUserFolder($uid);
			$path = (string)($st['folder'] ?? '');
			if ($path !== '' && AttackDrill::insideSandbox($path) && $uf->nodeExists(ltrim($path, '/'))) {
				$uf->get(ltrim($path, '/'))->delete();
			}
			if ($uf->nodeExists(AttackDrill::FOLDER)) {
				$p = $uf->get(AttackDrill::FOLDER);
				if ($p instanceof Folder && $p->getDirectoryListing() === []) {
					$p->delete();
				}
			}
			$this->emptyTrash($uid);
		} catch (\Throwable $e) {
			$this->logger->warning('Rewind attack drill cleanup: ' . $e->getMessage(), ['app' => 'rewind']);
		} finally {
			[Journal::$mute, FreezeWrapper::$bypass] = [$mute, $bypass];
		}
	}

	/** removes the drill's leftovers from the trash bin (only entries that came from the sandbox folder) */
	private function emptyTrash(string $uid): void {
		try {
			$user = $this->rewind->user($uid);
			$tm = \OCP\Server::get(ITrashManager::class);
			foreach ($this->rewind->trashItems($user) as $t) {
				if (str_starts_with(ltrim((string)$t->getOriginalLocation(), '/'), AttackDrill::FOLDER)) {
					$tm->removeItem($t);
				}
			}
		} catch (\Throwable $e) {
			$this->logger->info('Rewind attack drill: trash cleanup skipped: ' . $e->getMessage(), ['app' => 'rewind']);
		}
	}

	public function abort(int $id, string $uid, int $now): void {
		$l = $this->load($id, $uid);
		if ($l === null) {
			return;
		}
		$this->cleanup($uid, $l['st'], $now);
		$this->save($id, $l['st'], 'aborted', null, $now);
	}

	/** whole drill in one process (occ): every phase starts with a fresh file system setup, so the freeze of the previous phase applies */
	public function runAll(string $uid, int $now, ?callable $progress = null): array {
		FileEventListener::$clientOverride = AttackDrill::CLIENT;
		if (!\OC_User::getUser()) {
			\OC_User::setUserId($uid);
		}
		try {
			$s = $this->start($uid, $now);
			if (!$s['ok']) {
				return ['ok' => false, 'error' => $s['error']];
			}
			for ($n = 0; $n < 40; $n++) {
				\OC_Util::tearDownFS();
				\OC_Util::setupFS($uid);
				$r = $this->step($s['id'], $uid, time());
				if ($progress !== null) {
					$progress($r);
				}
				if (($r['done'] ?? false) || !($r['ok'] ?? false)) {
					return $r + ['id' => $s['id']];
				}
			}
			$this->abort($s['id'], $uid, time());
			return ['ok' => false, 'error' => 'timeout'];
		} finally {
			FileEventListener::$clientOverride = null;
		}
	}

	public function history(string $uid, int $limit = 10): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_adrill')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->andWhere($q->expr()->in('status', $q->createNamedParameter(['done', 'failed'], IQueryBuilder::PARAM_STR_ARRAY)))->orderBy('id', 'DESC')->setMaxResults($limit);
		return array_map(fn ($r) => ['id' => (int)$r['id'], 'uid' => (string)$r['uid'], 'started' => (int)$r['started'], 'finished' => $r['finished'] === null ? null : (int)$r['finished'], 'status' => (string)$r['status'], 'result' => json_decode((string)$r['result'], true)], $q->executeQuery()->fetchAll());
	}

	public function find(int $id, ?string $uid): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('rw_adrill')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		if ($uid !== null) {
			$q->andWhere($q->expr()->eq('uid', $q->createNamedParameter($uid)));
		}
		$r = $q->executeQuery()->fetch();
		return $r ? ['id' => (int)$r['id'], 'uid' => (string)$r['uid'], 'started' => (int)$r['started'], 'finished' => $r['finished'] === null ? null : (int)$r['finished'], 'status' => (string)$r['status'], 'result' => json_decode((string)$r['result'], true)] : null;
	}
}
