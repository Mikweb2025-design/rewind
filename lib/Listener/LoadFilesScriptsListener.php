<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Listener;

use OCA\Rewind\AppInfo\Application;
use OCA\Rewind\Service\Config;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Files app: registers the "Rewind to…" action. Init scripts run before the Files app reads its action list
 * (window._nc_fileactions, the registry of @nextcloud/files used by Nextcloud 28 and newer).
 * @template-implements IEventListener<Event>
 */
class LoadFilesScriptsListener implements IEventListener {
	public function __construct(private Config $config) {
	}

	public function handle(Event $event): void {
		if (!$this->config->get('enabled')) {
			return;
		}
		Util::addInitScript(Application::APP_ID, 'rw-i18n');
		Util::addInitScript(Application::APP_ID, 'rw-files');
		Util::addStyle(Application::APP_ID, 'rw-extra');
	}
}
