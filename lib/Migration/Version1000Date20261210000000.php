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

class Version1000Date20261210000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('lr_training_types')) {
			$t = $schema->getTable('lr_training_types');
			if (!$t->hasColumn('approver_users')) {
				$t->addColumn('approver_users', Types::TEXT, ['notnull' => false]);
			}
			if (!$t->hasColumn('approver_groups')) {
				$t->addColumn('approver_groups', Types::TEXT, ['notnull' => false]);
			}
		}
		return $schema;
	}
}
