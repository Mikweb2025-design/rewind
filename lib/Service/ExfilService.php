<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Service;

use OCA\Rewind\Domain\Exfil;
use OCA\Rewind\Listener\FileEventListener;
use OCP\Files\File;
use OCP\Files\Node;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\Share\IShare;

/** Data theft guard (0.4.0): journals downloads, new shares and purges of recovery points and turns them into Exfil signals. */
class ExfilService {
	/** files already journaled as downloaded in this request (a zip or a ranged read touches the same file again and again) */
	private static array $seen = [];

	public function __construct(private Journal $journal, private Config $config, private ICacheFactory $cache, private FreezeService $freeze) {
	}

	/** lazy: IncidentService itself needs this service */
	private function incidents(): IncidentService {
		return \OCP\Server::get(IncidentService::class);
	}

	public function enabled(): bool {
		return (bool)$this->config->get('enabled') && (bool)$this->config->get('exfil');
	}

	public function excluded(string $uid): bool {
		return in_array($uid, (array)$this->config->get('exfil_excluded'), true) || in_array($uid, (array)$this->config->get('excluded_users'), true);
	}

	/** options of Domain\Exfil from the admin settings (they are floors: the account's own normal is learned on top) */
	public function options(): array {
		$c = $this->config->all();
		return ['download_min_files' => (int)$c['exfil_download_files'], 'download_min_bytes' => (int)$c['exfil_download_mb'] * 1048576, 'links_min' => (int)$c['exfil_links'], 'trash_min' => (int)$c['exfil_trash'],
			'versions_min' => (int)$c['exfil_versions'], 'freeze_score' => (int)$c['freeze_level']];
	}

	/** a file is being read */
	public function download(Node $node, IRequest $request): void {
		// a download is an HTTP GET: reads while saving a file (metadata, previews, versions) are not
		if (!$this->enabled() || Journal::$mute || !$node instanceof File || $request->getMethod() !== 'GET') {
			return;
		}
		$p = FileEventListener::split($node->getPath());
		if ($p === null || $p[1] === '/') {
			return;
		}
		$uri = (string)$request->getRequestUri();
		// previews, thumbnails and avatars are reads of the file but not a download
		if (preg_match('#/(core/preview|apps/files/api/v1/thumbnails|apps/files_versions/preview|avatar|index\.php/core/preview)#i', $uri) === 1 || $request->getMethod() === 'HEAD') {
			return;
		}
		[$uid, $path] = $p;
		try {
			$id = $node->getId();
		} catch (\Throwable) {
			$id = null;
		}
		$k = $uid . '|' . ($id ?? $path) . '|' . FileEventListener::client($request);
		if (isset(self::$seen[$k])) {
			return;
		}
		self::$seen[$k] = true;
		$ua = (string)$request->getHeader('User-Agent');
		$meta = 0;
		if (preg_match('/mirall|nextcloud-desktop|nextcloud-android|nextcloud-ios|ios.*nextcloud|davx5|owncloud|csyncoC/i', $ua) === 1) {
			$meta |= Journal::M_SYNC;
		}
		if ($request->getHeader('Range') !== '') {
			$meta |= Journal::M_RANGED;
		}
		if (preg_match('#(/download(\.php)?($|\?|/)|ajax/download|[?&]files=|/s/[^/]+/download)#i', $uri) === 1 && !str_contains($uri, 'remote.php/dav')) {
			$meta |= Journal::M_ARCHIVE;
		}
		try {
			$size = $node->getSize();
		} catch (\Throwable) {
			$size = null;
		}
		$client = FileEventListener::client($request);
		$rid = $this->journal->add($uid, Journal::A_DOWNLOAD, $path, null, $id, $size, time(), $client, $ua, $request->getRemoteAddress(), 0, $meta);
		if ($rid > 0 && $rid % 10 === 0) {
			$this->incidents()->evaluateExfil($uid, $client, time());
		}
	}

	public function shareCreated(IShare $share, IRequest $request): void {
		if (!$this->enabled() || Journal::$mute) {
			return;
		}
		$uid = $share->getSharedBy();
		$link = $share->getShareType() === IShare::TYPE_LINK;
		$meta = 0;
		if ($link) {
			$meta |= ($share->getPassword() === null || $share->getPassword() === '') ? Journal::M_NOPASS : 0;
			$meta |= $share->getExpirationDate() === null ? Journal::M_NOEXP : 0;
		} elseif (in_array($share->getShareType(), [IShare::TYPE_EMAIL, IShare::TYPE_REMOTE, IShare::TYPE_REMOTE_GROUP], true)) {
			$meta |= Journal::M_EXTERNAL;
		}
		$path = '';
		try {
			$p = FileEventListener::split($share->getNode()->getPath());
			$path = $p[1] ?? '/' . $share->getNode()->getName();
		} catch (\Throwable) {
		}
		$client = FileEventListener::client($request);
		$this->journal->add($uid, $link ? Journal::A_SHARE_LINK : Journal::A_SHARE, $path, null, null, null, time(), $client, (string)$request->getHeader('User-Agent'), $request->getRemoteAddress(), 0, $meta);
		$this->incidents()->evaluateExfil($uid, $client, time());
	}

	/** trash items or versions were deleted by a person (not by the retention job) */
	public function purged(string $action, int $count, IRequest $request): void {
		if (!$this->enabled() || Journal::$mute || $count < 1) {
			return;
		}
		$uid = \OC_User::getUser();
		if (!is_string($uid) || $uid === '') {
			return;
		}
		$uri = (string)$request->getRequestUri();
		// the retention job and the quota cleanup delete old versions and trash items too: only requests that target them count
		if ($action === Journal::A_TRASH_PURGE && stripos($uri, 'trash') === false) {
			return;
		}
		if ($action === Journal::A_VER_DELETE && stripos($uri, 'version') === false && stripos($uri, 'trash') === false) {
			return;
		}
		$client = FileEventListener::client($request);
		$this->journal->add($uid, $action, '', null, null, $count, time(), $client, (string)$request->getHeader('User-Agent'), $request->getRemoteAddress());
		if (random_int(1, 5) === 1 || $count > 20) {
			$this->incidents()->evaluateExfil($uid, $client, time());
		}
	}

	/** what this account normally does (history of 14 days, learned once an hour) */
	private function baseline(string $uid, int $now): array {
		$c = $this->cache->isAvailable() ? $this->cache->createDistributed('rewind_exfil') : null;
		$k = 'b:' . $uid;
		$b = $c?->get($k);
		if (is_array($b)) {
			return $b;
		}
		$b = Exfil::baseline($this->journal->exfilEvents($uid, null, $now - 14 * 86400, 60000), $this->options());
		$c?->set($k, $b, 3600);
		return $b;
	}

	/** @return list<array> signals of Domain\Exfil for one device of an account (highest score first) */
	public function signals(string $uid, string $client, int $now): array {
		if (!$this->enabled() || $this->excluded($uid)) {
			return [];
		}
		// what happened before the last release or "false alarm" is not counted again
		$events = $this->journal->exfilEvents($uid, $client, max($now - 3600, $this->freeze->lastEnded($uid) + 1));
		if ($events === []) {
			return [];
		}
		return Exfil::analyze($events, $this->baseline($uid, $now), $this->options());
	}
}
