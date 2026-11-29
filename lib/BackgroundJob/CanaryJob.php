<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\BackgroundJob;

use OCA\Rewind\Service\CanaryService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/** Puts back missing decoy files (new accounts, decoys removed by the owner, after an attack). */
class CanaryJob extends TimedJob {
	public function __construct(ITimeFactory $time, private CanaryService $canary) {
		parent::__construct($time);
		$this->setInterval(3 * 3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		$this->canary->ensureAll();
	}
}
