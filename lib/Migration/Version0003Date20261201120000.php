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

/** 0.3.0: results of the restore drill */
class Version0003Date20261201120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('rw_drill')) {
			return null;
		}
		$t = $schema->createTable('rw_drill');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => true]);
		$t->addColumn('ts', Types::INTEGER, ['notnull' => true]);
		$t->addColumn('sampled', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$t->addColumn('ok', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$t->addColumn('bad', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$t->addColumn('score', Types::INTEGER, ['notnull' => false]);
		$t->addColumn('oldest', Types::INTEGER, ['notnull' => false]);
		$t->addColumn('result', Types::TEXT, ['notnull' => false]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['uid', 'ts'], 'rw_d_uid_ts');
		return $schema;
	}
}
