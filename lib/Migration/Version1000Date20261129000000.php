<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261129000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if (!$schema->hasTable('lr_training_orgs')) {
			$t = $schema->createTable('lr_training_orgs');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 200]);
			$t->addColumn('name_lc', Types::STRING, ['notnull' => true, 'length' => 200]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['name_lc'], 'lr_torg_name_lc_idx');
		}

		if ($schema->hasTable('lr_training_sessions')) {
			$t = $schema->getTable('lr_training_sessions');
			if (!$t->hasColumn('organisation_id')) {
				$t->addColumn('organisation_id', Types::BIGINT, ['notnull' => false]);
				$t->addIndex(['organisation_id'], 'lr_ts_org_idx');
			}
		}

		if ($schema->hasTable('lr_training_recs')) {
			$t = $schema->getTable('lr_training_recs');
			if (!$t->hasColumn('organisation_id')) {
				$t->addColumn('organisation_id', Types::BIGINT, ['notnull' => false]);
				$t->addIndex(['organisation_id'], 'lr_trec_org_idx');
			}
		}

		return $schema;
	}
}
