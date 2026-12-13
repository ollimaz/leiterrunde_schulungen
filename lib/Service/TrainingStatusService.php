<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Service;

use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Db\TrainingRecord;
use OCA\LeiterrundeSchulungen\Db\TrainingRecordMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper;

/**
 * Verbindet Regelwerk (TrainingRulesService) mit der Datenbank.
 */
class TrainingStatusService {
	public function __construct(
		private TrainingRulesService $rules,
		private TrainingTypeMapper $typeMapper,
		private TrainingRecordMapper $recordMapper,
		private PersonMapper $personMapper,
		private ModuleConfigService $settings,
		private PermissionService $perm,
		private TrainingApprovalService $approval,
	) {
	}

	/**
	 * Status aller aktiven, "required"-Typen + Mindeststunden-Checks + FZ für eine Person.
	 * @return array{types: array, hours: array, fz: array, overall: string}
	 */
	public function personStatus(Person $person, \DateTimeImmutable $at): array {
		$warnDays = (int)$this->settings->get('warn_days');
		$records = $this->recordMapper->findApprovedForPerson($person->getId());
		$allTypes = $this->typeMapper->findAll(true);
		$contributors = $this->contributorMap($allTypes);
		$byType = [];
		foreach ($records as $r) {
			$byType[$r->getTypeId()][] = $r;
		}
		$types = [];
		$states = [];
		$typeById = [];
		foreach ($allTypes as $type) {
			$typeById[$type->getId()] = $type;
		}
		foreach ($allTypes as $type) {
			if (!$type->getRequired() || $type->getIsFz()) {
				continue;
			}
			$typeRecords = $this->pool($type->getId(), $contributors, $byType);
			$types[] = $this->typeStatus($person, $type, $typeRecords, $typeById, $at, $warnDays);
			$states[] = $types[array_key_last($types)]['state'];
		}
		$hours = $this->hoursStatus($person, $at);
		foreach ($hours as $check) {
			$states[] = $check['state'];
		}
		$fzType = $this->fzType($allTypes);
		$fz = $this->fzStatusFromRecords($person, $fzType, $fzType === null ? [] : $this->pool($fzType->getId(), $contributors, $byType), $at, $warnDays);
		if ($fzType !== null && $fzType->getRequired()) {
			$states[] = $fz['state'];
		}
		return [
			'types' => $types,
			'hours' => $hours,
			'fz' => $fz,
			'overall' => $this->rules->overall($states),
		];
	}

	/**
	 * Für jeden Typ die Liste der Typ-IDs, deren Nachweise für ihn zählen:
	 * er selbst plus alle Typen, die ihn (transitiv) als parent_id haben.
	 * @param TrainingType[] $types
	 * @return array<int, int[]>
	 */
	private function contributorMap(array $types): array {
		$byId = [];
		foreach ($types as $t) {
			$byId[$t->getId()] = $t;
		}
		$map = [];
		foreach ($types as $t) {
			$map[$t->getId()] = [$t->getId()];
		}
		foreach ($types as $t) {
			$chain = [$t->getId() => true];
			$pid = $t->getParentId();
			while ($pid !== null && isset($byId[$pid]) && !isset($chain[$pid])) {
				$map[$pid][] = $t->getId();
				$chain[$pid] = true;
				$pid = $byId[$pid]->getParentId();
			}
		}
		return $map;
	}

	/** @param array<int, int[]> $contributors @param array<int, TrainingRecord[]> $byType */
	private function pool(int $typeId, array $contributors, array $byType): array {
		$out = [];
		foreach ($contributors[$typeId] ?? [$typeId] as $cid) {
			foreach ($byType[$cid] ?? [] as $r) {
				$out[] = $r;
			}
		}
		return $out;
	}

	private function typeStatus(Person $person, TrainingType $type, array $typeRecords, array $typeById, \DateTimeImmutable $at, int $warnDays): array {
		$res = $this->rules->typeState(
			array_map(static fn ($r) => self::recordStateInput($r), $typeRecords),
			$type->getValidityMonths(), $at, $warnDays
		);
		$showDetails = $this->canSeeDetails($person, $type);
		return [
			'type_id' => $type->getId(),
			'name' => $type->getName(),
			'state' => $res['state'],
			'attended' => $showDetails ? $res['attended'] : null,
			'expires' => $showDetails ? $res['expires'] : null,
			'records' => array_values(array_filter(array_map(function ($r) use ($person, $type, $typeById, $at, $warnDays) {
				if (!$this->canSeeRecordDetails($person, $r, $typeById)) {
					return null;
				}
				$record = $this->recordDetails($r);
				$status = $this->rules->typeState([self::recordStateInput($r)], $type->getValidityMonths(), $at, $warnDays);
				return $record + ['state' => $status['state'], 'expires' => $status['expires']];
			}, $typeRecords), static fn (?array $r): bool => $r !== null && in_array($r['state'], ['ok', 'warn'], true))),
		];
	}

	private static function recordStateInput(TrainingRecord $record): array {
		return [
			'attended_date' => $record->getAttendedDate(),
			'validity_months' => $record->getValidityMonths(),
		];
	}

	private function recordDetails(TrainingRecord $record): array {
		return [
			'id' => $record->getId(),
			'type_id' => $record->getTypeId(),
			'title' => $record->getTitle(),
			'attended_date' => $record->getAttendedDate(),
			'hours' => (float)$record->getHours(),
			'validity_months' => $record->getValidityMonths(),
		];
	}

	private function canSeeDetails(Person $person, TrainingType $type): bool {
		$own = $this->perm->currentPerson();
		return ($own !== null && $own->getId() === $person->getId())
			|| $this->approval->canViewType($type);
	}

	/** @param array<int, TrainingType> $typeById */
	private function canSeeRecordDetails(Person $person, TrainingRecord $record, array $typeById): bool {
		$own = $this->perm->currentPerson();
		if ($own !== null && $own->getId() === $person->getId()) {
			return true;
		}
		$type = $typeById[$record->getTypeId()] ?? null;
		return $type !== null && $this->approval->canViewType($type);
	}

	/**
	 * Mindeststunden-Checks: für jeden aktiven Typ mit min_hours > 0 werden die
	 * Stunden aller Nachweise seines Typs und seiner Kind-Typen im
	 * konfigurierten Zeitraum aufsummiert.
	 * @return array<int, array>
	 */
	public function hoursStatus(Person $person, \DateTimeImmutable $at): array {
		$warnDays = (int)$this->settings->get('warn_days');
		$types = $this->typeMapper->findAll(true);
		$typeById = [];
		foreach ($types as $type) {
			$typeById[$type->getId()] = $type;
		}
		$contributors = $this->contributorMap($types);
		$byType = [];
		foreach ($this->recordMapper->findApprovedForPerson($person->getId()) as $r) {
			$byType[$r->getTypeId()][] = $this->recordDetails($r);
		}
		$checks = [];
		foreach ($types as $type) {
			$minHours = (float)$type->getMinHours();
			if ($minHours <= 0) {
				continue;
			}
			$pool = [];
			foreach ($contributors[$type->getId()] ?? [] as $cid) {
				foreach ($byType[$cid] ?? [] as $r) {
					$pool[] = $r;
				}
			}
			$check = $this->rules->hoursState(
				$pool, $minHours,
				(int)$this->settings->get('hours_window_months'),
				$at, $warnDays
			);
			$check['records'] = array_values(array_filter($check['records'] ?? [], function (array $r) use ($person, $typeById): bool {
				$recordType = $typeById[$r['type_id'] ?? 0] ?? null;
				return $recordType !== null && $this->canSeeDetails($person, $recordType);
			}));
			if (!$this->canSeeDetails($person, $type)) {
				$check = array_intersect_key($check, array_flip(['state', 'required', 'window_months']));
			}
			$checks[] = ['type_id' => $type->getId(), 'name' => $type->getName()] + $check;
		}
		return $checks;
	}

	/** @param TrainingType[] $allTypes */
	private function fzType(array $allTypes): ?TrainingType {
		foreach ($allTypes as $type) {
			if ($type->getIsFz()) {
				return $type;
			}
		}
		return null;
	}

	private function fzStatusFromRecords(Person $person, ?TrainingType $type, array $records, \DateTimeImmutable $at, int $warnDays): array {
		if ($type === null) {
			return ['state' => TrainingRulesService::STATE_MISSING, 'issued' => null, 'expires' => null, 'required' => false, 'required_for_event' => false, 'type_id' => null, 'name' => null];
		}
		$res = $this->rules->typeState(
			array_map(static fn ($r) => self::recordStateInput($r), $records),
			$type->getValidityMonths(), $at, $warnDays
		);
		$out = [
			'type_id' => $type->getId(),
			'name' => $type->getName(),
			'state' => $res['state'],
			'issued' => $res['attended'],
			'expires' => $res['expires'],
			'required' => $type->getRequired(),
			'required_for_event' => $type->getRequiredForEvent(),
		];
		if ($this->canSeeDetails($person, $type)) {
			$out['records'] = array_values(array_filter(array_map(function (TrainingRecord $record) use ($type, $at, $warnDays) {
				$details = $this->recordDetails($record);
				$status = $this->rules->typeState([self::recordStateInput($record)], $type->getValidityMonths(), $at, $warnDays);
				return $details + ['state' => $status['state'], 'expires' => $status['expires']];
			}, $records), static fn (array $record): bool => in_array($record['state'], ['ok', 'warn'], true)));
			return $out;
		}
		return [
			'type_id' => $out['type_id'],
			'name' => $out['name'],
			'state' => $out['state'],
			'required' => $out['required'],
			'required_for_event' => $out['required_for_event'],
		];
	}

	/** @return array{state: string, issued?: ?string, expires?: ?string} */
	public function fzStatus(Person $person, \DateTimeImmutable $at): array {
		return $this->personStatus($person, $at)['fz'];
	}

	public function betreuerCheckById(int $personId, \DateTimeImmutable $at, bool $fzDetails): array {
		$person = $this->personMapper->find($personId);
		return $this->betreuerCheck($person, $at, $fzDetails);
	}

	/**
	 * Betreuer-Check: required_for_event Typen + FZ. The legacy $fzDetails flag is
	 * ignored; detail visibility is derived from the per-type ACL of the caller.
	 */
	public function betreuerCheck(Person $person, \DateTimeImmutable $at, bool $fzDetails): array {
		$warnDays = (int)$this->settings->get('warn_days');
		$records = $this->recordMapper->findApprovedForPerson($person->getId());
		$allTypes = $this->typeMapper->findAll(true);
		$contributors = $this->contributorMap($allTypes);
		$byType = [];
		foreach ($records as $r) {
			$byType[$r->getTypeId()][] = $r;
		}
		$types = [];
		$states = [];
		$fzType = null;
		foreach ($allTypes as $type) {
			if ($type->getIsFz()) {
				$fzType = $type;
				continue;
			}
			if (!$type->getRequiredForEvent()) {
				continue;
			}
			$typeRecords = $this->pool($type->getId(), $contributors, $byType);
			$res = $this->rules->typeState(
				array_map(static fn ($r) => self::recordStateInput($r), $typeRecords),
				$type->getValidityMonths(), $at, $warnDays
			);
			$types[] = [
				'type_id' => $type->getId(),
				'name' => $type->getName(),
				'state' => $res['state'],
				'expires' => $this->canSeeDetails($person, $type) ? $res['expires'] : null,
			];
			$states[] = $res['state'];
		}
		$fz = $this->fzStatusFromRecords($person, $fzType, $fzType === null ? [] : $this->pool($fzType->getId(), $contributors, $byType), $at, $warnDays);
		if ($fzType !== null && $fzType->getRequiredForEvent()) {
			$states[] = $fz['state'];
		}
		return [
			'person_id' => $person->getId(),
			'date' => $at->format('Y-m-d'),
			'types' => $types,
			'fz' => $fz,
			'overall' => $this->rules->overall($states),
		];
	}

	/**
	 * Statusmatrix für alle Personen in scope_statuses. The legacy $fzExpiry flag
	 * is ignored; detail visibility is derived from the per-type ACL of the caller.
	 * @return array<int, array>
	 */
	public function statusMatrix(\DateTimeImmutable $at, bool $fzExpiry = false): array {
		$persons = $this->personMapper->findByStatuses(array_map('trim', explode(',', $this->settings->get('scope_statuses'))));
		$out = [];
		foreach ($persons as $p) {
			$status = $this->personStatus($p, $at);
			$out[] = [
				'person' => [
					'id' => $p->getId(),
					'first_name' => $p->getFirstName(),
					'last_name' => $p->getLastName(),
					'status' => $p->getStatus(),
				],
				'types' => $status['types'],
				'hours' => $status['hours'],
				'fz' => $status['fz'],
				'overall' => $status['overall'],
			];
		}
		return $out;
	}
}
