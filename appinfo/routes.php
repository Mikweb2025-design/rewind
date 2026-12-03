<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'api#status', 'url' => '/api/status', 'verb' => 'GET'],
		['name' => 'api#folders', 'url' => '/api/folders', 'verb' => 'GET'],
		['name' => 'api#histogram', 'url' => '/api/histogram', 'verb' => 'GET'],
		['name' => 'api#activity', 'url' => '/api/activity', 'verb' => 'GET'],
		['name' => 'api#preview', 'url' => '/api/rewind/preview', 'verb' => 'POST'],
		['name' => 'api#rewind', 'url' => '/api/rewind', 'verb' => 'POST'],
		['name' => 'api#undo', 'url' => '/api/rewind/undo', 'verb' => 'POST'],
		['name' => 'api#incident', 'url' => '/api/incident/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'api#dismiss', 'url' => '/api/incident/{id}/dismiss', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
		['name' => 'api#report', 'url' => '/api/incident/{id}/report', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'api#compare', 'url' => '/api/compare', 'verb' => 'GET'],
		['name' => 'api#drill', 'url' => '/api/drill', 'verb' => 'GET'],
		['name' => 'api#drillRun', 'url' => '/api/drill', 'verb' => 'POST'],
		['name' => 'api#unfreeze', 'url' => '/api/unfreeze', 'verb' => 'POST'],
		['name' => 'admin#get', 'url' => '/admin/config', 'verb' => 'GET'],
		['name' => 'admin#save', 'url' => '/admin/config', 'verb' => 'POST'],
		['name' => 'admin#incidents', 'url' => '/admin/incidents', 'verb' => 'GET'],
		['name' => 'admin#unfreeze', 'url' => '/admin/unfreeze', 'verb' => 'POST'],
		['name' => 'admin#test', 'url' => '/admin/test', 'verb' => 'POST'],
		['name' => 'admin#coverage', 'url' => '/admin/coverage', 'verb' => 'GET'],
		['name' => 'admin#drills', 'url' => '/admin/drills', 'verb' => 'GET'],
		['name' => 'admin#drillAll', 'url' => '/admin/drills', 'verb' => 'POST'],
		['name' => 'admin#canaries', 'url' => '/admin/canaries', 'verb' => 'POST'],
		// 0.4.0 Security Center
		['name' => 'security#posture', 'url' => '/api/posture', 'verb' => 'GET'],
		['name' => 'security#postureFix', 'url' => '/api/posture/fix', 'verb' => 'POST'],
		['name' => 'security#radar', 'url' => '/api/radar', 'verb' => 'GET'],
		['name' => 'security#lockdownPreview', 'url' => '/api/lockdown', 'verb' => 'GET'],
		['name' => 'security#lockdownRun', 'url' => '/api/lockdown', 'verb' => 'POST'],
		['name' => 'security#lockdownRecreate', 'url' => '/api/lockdown/recreate', 'verb' => 'POST'],
		['name' => 'security#export', 'url' => '/api/incident/{id}/export', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'security_admin#postureFix', 'url' => '/admin/posture/fix', 'verb' => 'POST'],
		['name' => 'security_admin#verify', 'url' => '/admin/verify', 'verb' => 'POST'],
		['name' => 'security_admin#integrity', 'url' => '/admin/integrity', 'verb' => 'GET'],
		['name' => 'security_admin#channelTest', 'url' => '/admin/channel-test', 'verb' => 'POST'],
		['name' => 'security_admin#channelStats', 'url' => '/admin/channels', 'verb' => 'GET'],
		['name' => 'security_admin#webhookSecret', 'url' => '/admin/webhook-secret', 'verb' => 'POST'],
		['name' => 'security_admin#attackStart', 'url' => '/admin/attack-drill', 'verb' => 'POST'],
		['name' => 'security_admin#attackHistory', 'url' => '/admin/attack-drill', 'verb' => 'GET'],
		['name' => 'security_admin#attackStep', 'url' => '/admin/attack-drill/{id}/step', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
		['name' => 'security_admin#attackAbort', 'url' => '/admin/attack-drill/{id}/abort', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
		['name' => 'security_admin#attackReport', 'url' => '/admin/attack-drill/{id}/report', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'security_admin#lockdownList', 'url' => '/admin/lockdown', 'verb' => 'GET'],
		['name' => 'security_admin#lockdownSet', 'url' => '/admin/lockdown', 'verb' => 'POST'],
	],
];
