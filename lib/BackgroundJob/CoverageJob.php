<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\BackgroundJob;

use OCA\Rewind\Domain\Coverage;
use OCA\Rewind\Service\AlertService;
use OCA\Rewind\Service\Config;
use OCA\Rewind\Service\CoverageService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/** Once a week: tell the admins when versions or the trash bin keep too little for a rewind. */
class CoverageJob extends TimedJob {
	public function __construct(ITimeFactory $time, private CoverageService $coverage, private AlertService $alerts, private Config $config) {
		parent::__construct($time);
		$this->setInterval(7 * 86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		if (!$this->config->get('enabled')) {
			return;
		}
		$r = Coverage::evaluate($this->coverage->facts($this->time->getTime()));
		$this->alerts->coverage($r['status'] === 'bad', array_values(array_map(fn ($i) => $i['id'], array_filter($r['items'], fn ($i) => $i['level'] === 'bad'))));
	}
}
