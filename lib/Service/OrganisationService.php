<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Db\TrainingOrganisation;
use OCA\LeiterrundeSchulungen\Db\TrainingOrganisationMapper;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;

class OrganisationService {
	public const MAX_SUGGESTIONS = 15;

	public function __construct(
		private PermissionService $perm,
		private TrainingOrganisationMapper $orgs,
		private IDBConnection $db,
		private AuditService $audit,
	) {
	}

	/** All organisations for suggestion pickers; fuzzy-ranked when $q is given. */
	public function search(?string $q): array {
		$this->perm->require('app.access');
		$minimal = static fn ($o) => ['id' => $o->getId(), 'name' => $o->getName()];
		$all = $this->orgs->findAll();
		if ($q === null || trim($q) === '') {
			return array_map($minimal, $all);
		}
		return array_map($minimal, array_slice(self::rank($q, $all), 0, self::MAX_SUGGESTIONS));
	}

	/** Organisations with usage counts for the admin list. */
	public function usage(): array {
		$this->perm->require('training.types.write');
		$counts = $this->orgs->usageCounts();
		return array_map(static fn ($o) => $o->jsonSerialize() + ['usage' => $counts[$o->getId()] ?? 0],
			$this->orgs->findAll());
	}

	/** @return array{org: TrainingOrganisation, created: bool} */
	public function createOrGet(string $name): array {
		if (!$this->perm->has('training.records.submitOwn')
			&& !$this->perm->has('training.records.submitOther')
			&& !$this->perm->has('training.types.write')) {
			$this->perm->require('training.records.submitOther');
		}
		$uid = $this->perm->requireLoggedIn()->getUID();
		[$name, $nameLc] = self::normalize($name);
		$existing = $this->orgs->findByNameLc($nameLc);
		if ($existing !== null) {
			return ['org' => $existing, 'created' => false];
		}
		try {
			$org = $this->orgs->create($name, $nameLc, $uid);
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			$org = $this->orgs->findByNameLc($nameLc);
			if ($org === null) {
				throw $e;
			}
			return ['org' => $org, 'created' => false];
		}
		$this->audit->diff('training_organisation', $org->getId(), null,
			['_action' => 'created', 'name' => $org->getName()]);
		return ['org' => $org, 'created' => true];
	}

	public function rename(int $id, string $name): TrainingOrganisation {
		$this->perm->require('training.types.write');
		$org = $this->orgs->find($id);
		[$name, $nameLc] = self::normalize($name);
		$clash = $this->orgs->findByNameLc($nameLc);
		if ($clash !== null && $clash->getId() !== $org->getId()) {
			throw new ApiException('An organisation with this name already exists', 409);
		}
		$before = $org->jsonSerialize();
		$org->setName($name);
		$org->setNameLc($nameLc);
		$org = $this->orgs->save($org);
		$this->audit->diff('training_organisation', $org->getId(), $before, $org->jsonSerialize());
		return $org;
	}

	/** Delete the organisation; sessions and records keep their data with the reference cleared. */
	public function remove(int $id): void {
		$this->perm->require('training.types.write');
		$org = $this->orgs->find($id);
		$this->db->beginTransaction();
		try {
			$this->orgs->detach($id);
			$this->orgs->remove($org);
			$this->audit->diff('training_organisation', $id, $org->jsonSerialize(), ['_action' => 'deleted']);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** @return array{0: string, 1: string} display name and its lowercase lookup key */
	public static function normalize(string $name): array {
		$name = trim((string)preg_replace('/\s+/u', ' ', $name));
		if ($name === '' || mb_strlen($name) > 200) {
			throw new ApiException('Invalid organisation name', 422);
		}
		return [$name, mb_substr(mb_strtolower($name), 0, 200)];
	}

	/**
	 * Rank organisations for suggestions: exact, prefix and substring matches
	 * first, then typo-tolerant levenshtein matches on words and full names.
	 *
	 * @param TrainingOrganisation[] $orgs
	 * @return TrainingOrganisation[]
	 */
	public static function rank(string $query, array $orgs): array {
		$q = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $query)));
		$maxDist = max(1, intdiv(mb_strlen($q), 3));
		$scored = [];
		foreach ($orgs as $org) {
			$score = self::score($q, mb_strtolower($org->getName()), $maxDist);
			if ($score !== null) {
				$scored[] = [$score, $org];
			}
		}
		usort($scored, static fn ($a, $b) => $a[0] <=> $b[0]
			?: strcasecmp($a[1]->getName(), $b[1]->getName()));
		return array_map(static fn ($s) => $s[1], $scored);
	}

	private static function score(string $q, string $n, int $maxDist): ?float {
		if ($n === $q) {
			return 0.0;
		}
		if (str_starts_with($n, $q)) {
			return 0.3;
		}
		if (str_contains($n, $q) || str_contains($q, $n)) {
			return 0.6;
		}
		// levenshtein() is limited to 255 bytes; longer names only get exact/substring matching.
		if (strlen($q) > 255) {
			return null;
		}
		foreach (preg_split('/[\s\-_\/]+/u', $n) ?: [] as $word) {
			if ($word !== '' && strlen($word) <= 255 && levenshtein($q, $word) <= $maxDist) {
				return 2.0;
			}
		}
		// multi-word query: every query word must fuzzy-match some name word (any order)
		$qWords = array_filter(preg_split('/[\s\-_\/]+/u', $q) ?: [], static fn ($w) => $w !== '');
		$nWords = array_filter(preg_split('/[\s\-_\/]+/u', $n) ?: [], static fn ($w) => $w !== '');
		if (count($qWords) > 1 && $nWords !== []) {
			$all = true;
			foreach ($qWords as $qw) {
				$hit = false;
				foreach ($nWords as $nw) {
					if (strlen($qw) <= 255 && strlen($nw) <= 255 && levenshtein($qw, $nw) <= max(1, intdiv(strlen($qw), 4))) {
						$hit = true;
						break;
					}
				}
				if (!$hit) {
					$all = false;
					break;
				}
			}
			if ($all) {
				return 2.5;
			}
		}
		if (strlen($n) <= 255 && levenshtein($q, $n) <= $maxDist) {
			return 3.0;
		}
		return null;
	}
}
