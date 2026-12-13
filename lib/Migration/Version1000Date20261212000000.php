<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261212000000 extends SimpleMigrationStep {
	private const FZ_TYPE_NAME = "F\u{00fc}hrungszeugnis";

	public function __construct(private IDBConnection $db) {
	}

	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('lr_fz') || !$schema->hasTable('lr_training_types') || !$schema->hasTable('lr_training_recs')) {
			return;
		}
		$typeId = $this->ensureFzType();
		$this->copyFzRows($typeId);
		$this->deleteObsoleteConfig();
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('lr_fz')) {
			$schema->dropTable('lr_fz');
		}
		return $schema;
	}

	private function ensureFzType(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('lr_training_types')
			->where($qb->expr()->eq('is_fz', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();
		if ($row !== false) {
			return (int)$row['id'];
		}

		$insert = $this->db->getQueryBuilder();
		$insert->insert('lr_training_types')
			->values([
				'name' => $insert->createNamedParameter(self::FZ_TYPE_NAME),
				'validity_months' => $insert->createNamedParameter($this->configInt('fz_default_valid_months', 36, [36, 60]), IQueryBuilder::PARAM_INT),
				'min_hours' => $insert->createNamedParameter('0.00'),
				'required' => $insert->createNamedParameter($this->configBool('fz_required', true), IQueryBuilder::PARAM_BOOL),
				'required_for_event' => $insert->createNamedParameter($this->configBool('fz_required_for_event', true), IQueryBuilder::PARAM_BOOL),
				'sort' => $insert->createNamedParameter(-100, IQueryBuilder::PARAM_INT),
				'active' => $insert->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
				'approver_users' => $insert->createNamedParameter('[]'),
				'approver_groups' => $insert->createNamedParameter('[]'),
				'viewer_users' => $insert->createNamedParameter('[]'),
				'viewer_groups' => $insert->createNamedParameter('[]'),
				'editor_users' => $insert->createNamedParameter('[]'),
				'editor_groups' => $insert->createNamedParameter('[]'),
				'is_fz' => $insert->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
			]);
		$insert->executeStatement();
		return (int)$this->db->lastInsertId('lr_training_types');
	}

	private function copyFzRows(int $typeId): void {
		$select = $this->db->getQueryBuilder();
		$select->select('*')->from('lr_fz');
		$rows = $select->executeQuery()->fetchAll();
		foreach ($rows as $row) {
			if ($this->migrationRowExists($typeId, $row)) {
				continue;
			}
			$createdAt = (int)($row['created_at'] ?? time());
			$createdBy = (string)($row['created_by'] ?? '');
			$issuedAt = substr((string)$row['issued_at'], 0, 10);
			$insert = $this->db->getQueryBuilder();
			$insert->insert('lr_training_recs')
				->values([
					'person_id' => $insert->createNamedParameter((int)$row['person_id'], IQueryBuilder::PARAM_INT),
					'type_id' => $insert->createNamedParameter($typeId, IQueryBuilder::PARAM_INT),
					'attended_date' => $insert->createNamedParameter($issuedAt),
					'hours' => $insert->createNamedParameter('0.00'),
					'title' => $insert->createNamedParameter(self::FZ_TYPE_NAME),
					'notes' => $insert->createNamedParameter($row['notes'] ?? null, ($row['notes'] ?? null) === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
					'status' => $insert->createNamedParameter('approved'),
					'decided_by' => $insert->createNamedParameter($createdBy),
					'decided_at' => $insert->createNamedParameter($createdAt, IQueryBuilder::PARAM_INT),
					'created_by' => $insert->createNamedParameter($createdBy),
					'created_at' => $insert->createNamedParameter($createdAt, IQueryBuilder::PARAM_INT),
					'validity_months' => $insert->createNamedParameter((int)$row['valid_months'], IQueryBuilder::PARAM_INT),
				]);
			$insert->executeStatement();
		}
	}

	private function migrationRowExists(int $typeId, array $row): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('lr_training_recs')
			->where($qb->expr()->eq('type_id', $qb->createNamedParameter($typeId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('person_id', $qb->createNamedParameter((int)$row['person_id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('attended_date', $qb->createNamedParameter(substr((string)$row['issued_at'], 0, 10))))
			->andWhere($qb->expr()->eq('created_at', $qb->createNamedParameter((int)$row['created_at'], IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		return $qb->executeQuery()->fetch() !== false;
	}

	private function configBool(string $key, bool $default): bool {
		$value = $this->configValue($key);
		if ($value === null) {
			return $default;
		}
		return !in_array(strtolower(trim($value)), ['0', 'false', 'no', 'off'], true);
	}

	/** @param int[] $allowed */
	private function configInt(string $key, int $default, array $allowed): int {
		$value = $this->configValue($key);
		$int = $value === null ? $default : (int)$value;
		return in_array($int, $allowed, true) ? $int : $default;
	}

	private function configValue(string $key): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('configvalue')->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter('leiterrunde_schulungen')))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter($key)))
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();
		return $row === false ? null : (string)$row['configvalue'];
	}

	private function deleteObsoleteConfig(): void {
		$delete = $this->db->getQueryBuilder();
		$delete->delete('appconfig')
			->where($delete->expr()->eq('appid', $delete->createNamedParameter('leiterrunde_schulungen')))
			->andWhere($delete->expr()->in('configkey', $delete->createNamedParameter([
				'fz_approver_users',
				'fz_approver_groups',
				'fz_default_valid_months',
				'fz_required',
				'fz_required_for_event',
			], IQueryBuilder::PARAM_STR_ARRAY)));
		$delete->executeStatement();
	}
}
