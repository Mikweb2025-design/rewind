<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Listener;

use OCA\Rewind\Service\ExfilService;
use OCA\Rewind\Service\Journal;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\IRequest;
use OCP\Share\Events\ShareCreatedEvent;
use Psr\Log\LoggerInterface;

/** Reads and new shares for the data theft guard. @template-implements IEventListener<Event> */
class ExfilListener implements IEventListener {
	public function __construct(private ExfilService $exfil, private IRequest $request, private LoggerInterface $logger) {
	}

	public function handle(Event $event): void {
		try {
			if ($event instanceof BeforeNodeReadEvent) {
				$this->exfil->download($event->getNode(), $this->request);
			} elseif ($event instanceof ShareCreatedEvent) {
				$this->exfil->shareCreated($event->getShare(), $this->request);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Rewind exfil: ' . $e->getMessage(), ['app' => 'rewind']);
		}
	}

	/** hook slots: \OCP\Trashbin preDelete / preDeleteAll and \OCP\Versions preDelete */
	public static function trashDelete(array $params): void {
		self::purged(Journal::A_TRASH_PURGE, 1);
	}

	public static function trashDeleteAll(array $params): void {
		self::purged(Journal::A_TRASH_PURGE, max(1, count((array)($params['paths'] ?? []))));
	}

	public static function versionDelete(array $params): void {
		// deleted because the retention or the quota asked for it: not a person
		if (in_array($params['trigger'] ?? null, [1, 2] /* retention constraint, quota exceeded */, true)) {
			return;
		}
		self::purged(Journal::A_VER_DELETE, 1);
	}

	private static function purged(string $action, int $n): void {
		try {
			\OCP\Server::get(ExfilService::class)->purged($action, $n, \OCP\Server::get(IRequest::class));
		} catch (\Throwable $e) {
			\OCP\Server::get(LoggerInterface::class)->warning('Rewind exfil: ' . $e->getMessage(), ['app' => 'rewind']);
		}
	}
}
