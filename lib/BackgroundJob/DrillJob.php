<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\BackgroundJob;

use OCA\Rewind\Service\Config;
use OCA\Rewind\Service\DrillService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Once a week: a restore drill for every watched account (reads a sample of versions and trash items back, changes nothing). */
class DrillJob extends TimedJob {
	public function __construct(ITimeFactory $time, private DrillService $drill, private Config $config, private LoggerInterface $logger) {
		parent::__construct($time);
		$this->setInterval(7 * 86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		if (!$this->config->get('enabled')) {
			return;
		}
		$now = $this->time->getTime();
		foreach (array_slice($this->drill->accounts(), 0, 500) as $uid) {
			try {
				$this->drill->run($uid, $now);
			} catch (\Throwable $e) {
				$this->logger->warning('Rewind restore drill failed for ' . $uid . ': ' . $e->getMessage(), ['app' => 'rewind']);
			}
		}
	}
}
