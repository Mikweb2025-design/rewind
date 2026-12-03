<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Rewind\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** 0.4.0 Security Center: hash chain, alert outbox, posture history, attack drills, lockdowns */
class Version0004Date20261203120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if ($schema->hasTable('rw_journal') && !$schema->getTable('rw_journal')->hasColumn('meta')) {
			// descriptive bits of events (sync client, ranged read, archive download, external share, link without password/expiry): never a suspicion by themselves
			$schema->getTable('rw_journal')->addColumn('meta', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$changed = true;
		}

		if (!$schema->hasTable('rw_chain')) {
			$t = $schema->createTable('rw_chain');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('ts', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('kind', Types::STRING, ['length' => 24, 'notnull' => true]);
			$t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('ref', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('data', Types::TEXT, ['notnull' => false]);
			$t->addColumn('prev', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('hash', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->setPrimaryKey(['id']);
			// two writers can never extend the same link: the second insert fails and retries on the new head
			$t->addUniqueIndex(['prev'], 'rw_c_prev');
			$t->addIndex(['kind', 'uid'], 'rw_c_kind');
			$changed = true;
		}
		if (!$schema->hasTable('rw_outbox')) {
			$t = $schema->createTable('rw_outbox');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('channel', Types::STRING, ['length' => 12, 'notnull' => true]);
			$t->addColumn('event', Types::STRING, ['length' => 32, 'notnull' => true]);
			$t->addColumn('payload', Types::TEXT, ['notnull' => true]);
			$t->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('next_try', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('status', Types::STRING, ['length' => 8, 'notnull' => true, 'default' => 'pending']);
			$t->addColumn('created', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('last_error', Types::STRING, ['length' => 190, 'notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['status', 'next_try'], 'rw_ob_due');
			$changed = true;
		}
		if (!$schema->hasTable('rw_posture')) {
			$t = $schema->createTable('rw_posture');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => true, 'default' => '']);
			$t->addColumn('day', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('score', Types::INTEGER, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['uid', 'day'], 'rw_p_uid_day');
			$changed = true;
		}
		if (!$schema->hasTable('rw_adrill')) {
			$t = $schema->createTable('rw_adrill');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('started', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('finished', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('status', Types::STRING, ['length' => 12, 'notnull' => true, 'default' => 'running']);
			$t->addColumn('nonce', Types::STRING, ['length' => 40, 'notnull' => true]);
			$t->addColumn('state', Types::TEXT, ['notnull' => false]);
			$t->addColumn('result', Types::TEXT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['uid', 'started'], 'rw_ad_uid');
			$changed = true;
		}
		if (!$schema->hasTable('rw_lockdown')) {
			$t = $schema->createTable('rw_lockdown');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('started', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('by_who', Types::STRING, ['length' => 64, 'notnull' => true, 'default' => '']);
			$t->addColumn('lifted', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('lifted_by', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('tokens', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('shares', Types::TEXT, ['notnull' => false]);
			$t->addColumn('incident_id', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['uid', 'lifted'], 'rw_ld_uid');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
