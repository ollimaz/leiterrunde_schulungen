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

class Version1000Date20261213000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('lr_training_types')) {
			$t = $schema->getTable('lr_training_types');
			if (!$t->hasColumn('allow_own_submit')) {
				$t->addColumn('allow_own_submit', Types::BOOLEAN, ['notnull' => true, 'default' => true]);
			}
			if (!$t->hasColumn('own_file_required')) {
				$t->addColumn('own_file_required', Types::BOOLEAN, ['notnull' => true, 'default' => true]);
			}
		}
		return $schema;
	}
}
