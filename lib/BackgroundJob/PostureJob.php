<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\BackgroundJob;

use OCA\Rewind\Service\PostureService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Daily snapshot of the instance score and of the score of every account (history sparkline). */
class PostureJob extends TimedJob {
	public function __construct(ITimeFactory $time, private PostureService $posture, private LoggerInterface $logger) {
		parent::__construct($time);
		$this->setInterval(86400);
	}

	protected function run($argument): void {
		$now = $this->time->getTime();
		try {
			$this->posture->snapshot(null, $now);
			foreach ($this->posture->allAccountsForSnapshot() as $uid) {
				$this->posture->snapshot($uid, $now);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Rewind posture snapshot: ' . $e->getMessage(), ['app' => 'rewind']);
		}
	}
}
