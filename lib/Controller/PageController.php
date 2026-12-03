<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Controller;

use OCA\Rewind\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
	public function __construct(IRequest $request) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'rw-i18n');
		Util::addScript(Application::APP_ID, 'rw-gauge');
		Util::addScript(Application::APP_ID, 'rw-radar');
		Util::addScript(Application::APP_ID, 'rw-app');
		Util::addScript(Application::APP_ID, 'rw-center');
		Util::addStyle(Application::APP_ID, 'rewind');
		Util::addStyle(Application::APP_ID, 'rw-security');
		Util::addStyle(Application::APP_ID, 'rw-center');
		return new TemplateResponse(Application::APP_ID, 'main');
	}
}
