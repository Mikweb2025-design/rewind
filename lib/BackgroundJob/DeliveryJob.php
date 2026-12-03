<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\BackgroundJob;

use OCA\Rewind\Service\ChannelService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Every minute: retries alerts (webhook, ntfy) that did not arrive, with growing waits; also clears old outbox rows. */
class DeliveryJob extends TimedJob {
	public function __construct(ITimeFactory $time, private ChannelService $channels) {
		parent::__construct($time);
		$this->setInterval(60);
	}

	protected function run($argument): void {
		$now = $this->time->getTime();
		$this->channels->deliverDue($now, 30);
		$this->channels->purge($now - 14 * 86400);
	}
}
