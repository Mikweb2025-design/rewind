<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Listener;

use OCA\Rewind\Domain\AttackDrill;
use OCA\Rewind\Domain\Canary;
use OCA\Rewind\Domain\Entropy;
use OCA\Rewind\Domain\Signals;
use OCA\Rewind\Service\CanaryService;
use OCA\Rewind\Service\Config;
use OCA\Rewind\Service\FreezeService;
use OCA\Rewind\Service\IncidentService;
use OCA\Rewind\Service\Journal;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\Node;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Server;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<Event> */
class FileEventListener implements IEventListener {
	/** file ids captured before a delete (after the delete the node has no id any more) */
	private static array $deleting = [];
	/** paths created in this request: the write event that follows a create is not a second change */
	private static array $created = [];
	private static int $analysed = 0;
	/** set by the attack drill in occ (no HTTP request): every file event of this process counts for the drill device */
	public static ?string $clientOverride = null;
	private static ?array $drillNonce = null;

	public function __construct(private Journal $journal, private Config $config, private IncidentService $incidents, private IUserSession $session, private IRequest $request, private LoggerInterface $logger,
		private CanaryService $canary, private FreezeService $freeze) {
	}

	public function handle(Event $event): void {
		$placing = CanaryService::$placing;
		// Rewind placing its own decoy files: not a change of the user
		if (!$this->config->get('enabled') || $placing || Journal::$mute) {
			return;
		}
		try {
			$this->dispatch($event);
		} catch (\Throwable $e) {
			// never break a file operation because of the journal
			$this->logger->warning('Rewind journal: ' . $e->getMessage(), ['app' => 'rewind']);
		}
	}

	private function dispatch(Event $event): void {
		if ($event instanceof BeforeNodeDeletedEvent) {
			$n = $event->getNode();
			try {
				self::$deleting[$n->getPath()] = $n->getId();
			} catch (\Throwable) {
			}
			return;
		}
		if ($event instanceof NodeRenamedEvent) {
			$this->record('rename', $event->getTarget(), $event->getSource());
		} elseif ($event instanceof NodeCopiedEvent) {
			$this->record('copy', $event->getTarget(), null);
		} elseif ($event instanceof NodeCreatedEvent) {
			self::$created[$event->getNode()->getPath()] = true;
			$this->record('create', $event->getNode(), null);
		} elseif ($event instanceof NodeWrittenEvent) {
			$p = $event->getNode()->getPath();
			if (isset(self::$created[$p])) {
				unset(self::$created[$p]);
				return;
			}
			$this->record('write', $event->getNode(), null);
		} elseif ($event instanceof NodeDeletedEvent) {
			$this->record('delete', $event->getNode(), null);
		}
	}

	/** "/alice/files/Docs/a.txt" -> ['alice', '/Docs/a.txt'] */
	public static function split(string $path): ?array {
		return preg_match('#^/([^/]+)/files(/.*)?$#', $path, $m) === 1 ? [$m[1], ($m[2] ?? '') === '' ? '/' : $m[2]] : null;
	}

	private function record(string $action, Node $node, ?Node $old): void {
		$p = self::split($node->getPath());
		if ($p === null || $p[1] === '/') {
			return;
		}
		[$uid, $path] = $p;
		$client = self::client($this->request);
		// if this client is already frozen, don't journal refused operations (they add noise to incident counts)
		if ($this->freeze->isFrozen($uid, $client) && !$this->freeze->frozenThisRequest($uid)) {
			return;
		}
		$oldPath = null;
		if ($old !== null) {
			$o = self::split($old->getPath());
			if ($o === null || $o[0] !== $uid) {
				// moved in from another account/mount: count as create
				$action = 'create';
			} else {
				$oldPath = $o[1];
			}
		}
		$id = null;
		if ($action === 'delete') {
			$id = self::$deleting[$node->getPath()] ?? null;
			unset(self::$deleting[$node->getPath()]);
		} else {
			try {
				$id = $node->getId();
			} catch (\Throwable) {
			}
		}
		$size = null;
		$flags = 0;
		$name = basename($path);
		if (in_array($action, ['create', 'rename', 'copy', 'write'], true)) {
			if (Signals::ransomName($name) && ($action !== 'write') && ($action !== 'rename' || Signals::suspiciousRename((string)$oldPath, $path))) {
				$flags |= Journal::F_RANSOM_NAME;
			}
			if (Signals::ransomNote($name) && $action !== 'rename') {
				$flags |= Journal::F_NOTE;
			}
			if ($node instanceof File && self::$analysed < 60) {
				try {
					$size = $node->getSize();
					if ($size >= 1024 && $action !== 'rename') {
						self::$analysed++;
						// Rewind reading the file itself is not a download
						Journal::$mute = true;
						try {
							$h = $node->fopen('r');
							$sample = $h ? (string)fread($h, 4096) : '';
							$h && fclose($h);
						} finally {
							Journal::$mute = false;
						}
						$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
						if (Entropy::looksEncrypted($ext, $sample)) {
							$flags |= Journal::F_ENCRYPTED;
						}
					}
				} catch (\Throwable) {
				}
			}
		}
		$ts = time();
		$client = self::client($this->request);
		$ua = $client === AttackDrill::CLIENT ? AttackDrill::UA : (string)$this->request->getHeader('User-Agent');
		$ip = $this->request->getRemoteAddress();
		// decoy files: a rewind repairing them (op set) never trips the shield
		$trip = Journal::$op === null && $this->canary->enabled() ? Canary::classify($action, $path, $oldPath, $ua) : null;
		if ($trip === 'hard') {
			$flags |= Journal::F_CANARY;
		} elseif ($trip === 'soft') {
			$flags |= Journal::F_CANARY_SOFT;
		}
		$id2 = $this->journal->add($uid, $action, $path, $oldPath, $id, $size, $ts, $client, $ua, $ip, $flags);
		// look at the numbers: always when something suspicious was just written, otherwise every 10th event
		if (Journal::$op === null && ($flags > 0 || $id2 % 10 === 0)) {
			$score = $this->incidents->evaluate($uid, $client, $ts);
			if ($trip === 'soft' && $score < (int)$this->config->get('observe_level')) {
				$this->incidents->warnCanary($uid, $client, $ts, $path);
			}
		}
		if ($trip === 'soft' && $action === 'delete') {
			// the owner removed a decoy in the web interface: put it back at once
			$this->canary->ensure($uid);
		}
	}

	private static function drillActive(string $given): bool {
		self::$drillNonce ??= (function (): array {
			try {
				$v = \OCP\Server::get(\OCP\IAppConfig::class)->getValueString('rewind', 'drill_nonce', '', true);
			} catch (\Throwable) {
				$v = '';
			}
			$p = explode(':', $v);
			return ['nonce' => $p[0], 'until' => (int)($p[1] ?? 0)];
		})();
		return self::$drillNonce['nonce'] !== '' && self::$drillNonce['until'] > time() && hash_equals(self::$drillNonce['nonce'], $given);
	}

	/** short device id: stable for one app/IP combination (the session id changes with every request on WebDAV) */
	public static function client(IRequest $request): string {
		if (self::$clientOverride !== null) {
			return self::$clientOverride;
		}
		// the attack drill of the admin page marks its own requests with a one time header (valid while a drill runs): its own "device"
		$h = (string)$request->getHeader('X-Rewind-Drill');
		if ($h !== '' && self::drillActive($h)) {
			return AttackDrill::CLIENT;
		}
		$ua = (string)$request->getHeader('User-Agent');
		$ua = preg_replace('#/[\d.]+#', '', $ua) ?? $ua;
		$ip = $request->getRemoteAddress();
		return $ip === '' && $ua === '' ? 'cli' : substr(sha1($ua . '|' . $ip), 0, 12);
	}
}
