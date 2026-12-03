<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Migration;

use OCA\Rewind\Service\ChainService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/** After the upgrade to 0.4.0: starts the tamper evident chain (older journal rows are marked as legacy). */
class StartChain implements IRepairStep {
	public function __construct(private ChainService $chain) {
	}

	public function getName(): string {
		return 'Rewind: start the tamper evident journal chain';
	}

	public function run(IOutput $output): void {
		try {
			$this->chain->start(time());
			$this->chain->seal(time());
		} catch (\Throwable $e) {
			$output->warning('Rewind chain not started: ' . $e->getMessage());
		}
	}
}
