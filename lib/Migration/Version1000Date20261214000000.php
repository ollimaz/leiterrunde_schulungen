<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Migration;

use Closure;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261214000000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('lr_training_types')) {
			$t = $schema->getTable('lr_training_types');
			if (!$t->hasColumn('form_config')) {
				$t->addColumn('form_config', Types::TEXT, ['notnull' => false]);
			}
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$schema = $schemaClosure();
		if (!$schema->hasTable('lr_training_types') || !$schema->getTable('lr_training_types')->hasColumn('form_config')) {
			return;
		}
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'parent_id', 'min_hours', 'own_file_required', 'is_fz', 'form_config')->from('lr_training_types');
		$rows = $select->executeQuery()->fetchAll();
		$byId = [];
		foreach ($rows as $row) {
			$byId[(int)$row['id']] = $row;
		}
		foreach ($rows as $row) {
			if ($row['form_config'] !== null) {
				continue;
			}
			$hoursMode = $this->typeOrAncestorsTrackHours((int)$row['id'], $byId)
				? TrainingType::FORM_MODE_OPTIONAL
				: TrainingType::FORM_MODE_HIDDEN;
			$fileMode = $this->boolValue($row['own_file_required'] ?? null, true)
				? TrainingType::FORM_MODE_REQUIRED
				: TrainingType::FORM_MODE_OPTIONAL;
			if ($this->boolValue($row['is_fz'] ?? null, false)) {
				$fileMode = TrainingType::FORM_MODE_OPTIONAL;
			}
			$config = TrainingType::defaultFormConfig($hoursMode, $fileMode);
			$update = $this->db->getQueryBuilder();
			$update->update('lr_training_types')
				->set('form_config', $update->createNamedParameter(json_encode($config, JSON_THROW_ON_ERROR)))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
			$update->executeStatement();
		}
	}

	/** @param array<int, array<string, mixed>> $types */
	private function typeOrAncestorsTrackHours(int $id, array $types): bool {
		$seen = [];
		while (isset($types[$id]) && !isset($seen[$id])) {
			if ((float)$types[$id]['min_hours'] > 0) {
				return true;
			}
			$seen[$id] = true;
			$parent = $types[$id]['parent_id'];
			if ($parent === null) {
				return false;
			}
			$id = (int)$parent;
		}
		return false;
	}

	private function boolValue(mixed $value, bool $default): bool {
		if ($value === null) {
			return $default;
		}
		return !in_array(strtolower((string)$value), ['0', 'false', 'no', 'off', ''], true);
	}
}
