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

class Version1000Date20261211000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('lr_training_types')) {
			$t = $schema->getTable('lr_training_types');
			foreach (['viewer_users', 'viewer_groups', 'editor_users', 'editor_groups'] as $column) {
				if (!$t->hasColumn($column)) {
					$t->addColumn($column, Types::TEXT, ['notnull' => false]);
				}
			}
			if (!$t->hasColumn('is_fz')) {
				$t->addColumn('is_fz', Types::BOOLEAN, ['notnull' => true, 'default' => false]);
			}
		}
		if ($schema->hasTable('lr_training_recs')) {
			$t = $schema->getTable('lr_training_recs');
			if (!$t->hasColumn('validity_months')) {
				$t->addColumn('validity_months', Types::INTEGER, ['notnull' => false]);
			}
		}
		return $schema;
	}
}
