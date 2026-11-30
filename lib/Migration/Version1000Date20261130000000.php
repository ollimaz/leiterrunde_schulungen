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

class Version1000Date20261130000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('lr_training_types')) {
			$t = $schema->getTable('lr_training_types');
			if (!$t->hasColumn('min_hours')) {
				$t->addColumn('min_hours', Types::DECIMAL, ['notnull' => true, 'precision' => 6, 'scale' => 2, 'default' => 0]);
			}
			if (!$t->hasColumn('parent_id')) {
				$t->addColumn('parent_id', Types::BIGINT, ['notnull' => false]);
				$t->addIndex(['parent_id'], 'lr_ttype_parent_idx');
			}
		}
		return $schema;
	}
}
