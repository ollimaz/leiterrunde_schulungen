<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<TrainingOrganisation> */
class TrainingOrganisationMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_training_orgs', TrainingOrganisation::class);
	}

	public function find(int $id): TrainingOrganisation {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	public function findByNameLc(string $nameLc): ?TrainingOrganisation {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('name_lc', $qb->createNamedParameter($nameLc)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function create(string $name, string $nameLc, string $uid): TrainingOrganisation {
		$org = new TrainingOrganisation();
		$org->setName($name);
		$org->setNameLc($nameLc);
		$org->setCreatedBy($uid);
		$org->setCreatedAt(time());
		return $this->insert($org);
	}

	/** @return TrainingOrganisation[] all organisations, alphabetical */
	public function findAll(int $limit = 5000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->orderBy('name_lc', 'ASC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function save(TrainingOrganisation $org): TrainingOrganisation {
		return $this->update($org);
	}

	public function remove(TrainingOrganisation $org): void {
		$this->delete($org);
	}

	/** Usage counts per organisation id across sessions and records. @return array<int,int> */
	public function usageCounts(): array {
		$counts = [];
		foreach (['lr_training_sessions', 'lr_training_recs'] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('organisation_id')->selectAlias($qb->func()->count('*'), 'n')
				->from($table)
				->where($qb->expr()->isNotNull('organisation_id'))
				->groupBy('organisation_id');
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$id = (int)$row['organisation_id'];
				$counts[$id] = ($counts[$id] ?? 0) + (int)$row['n'];
			}
			$result->closeCursor();
		}
		return $counts;
	}

	/** Clear the organisation reference on sessions and records. */
	public function detach(int $id): void {
		foreach (['lr_training_sessions', 'lr_training_recs'] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->update($table)
				->set('organisation_id', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
				->where($qb->expr()->eq('organisation_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}
	}
}
