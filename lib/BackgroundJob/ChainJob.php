<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\BackgroundJob;

use OCA\Rewind\Service\ChainService;
use OCA\Rewind\Service\Config;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;

/** Hourly: seals the new journal rows into the hash chain and stores an anchor; once a day also verifies everything. */
class ChainJob extends TimedJob {
	public function __construct(ITimeFactory $time, private ChainService $chain, private Config $config, private IAppConfig $app) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		if (!$this->config->get('enabled')) {
			return;
		}
		$now = $this->time->getTime();
		$this->chain->start($now);
		$this->chain->seal($now);
		if ($this->app->getValueInt(Config::APP, 'chain_checked', 0, true) < $now - 86000) {
			$r = $this->chain->verify($now);
			$this->app->setValueString(Config::APP, 'chain_state', $r['ok'] ? 'ok' : 'broken', true);
			$this->app->setValueInt(Config::APP, 'chain_checked', $now, true);
		}
	}
}
