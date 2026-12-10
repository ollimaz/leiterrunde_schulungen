<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Service;

use OCA\LeiterrundeSchulungen\Db\FzRecordMapper;
use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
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
		private FzRecordMapper $fzMapper,
		private PersonMapper $personMapper,
		private ModuleConfigService $settings,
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
		$pool = function (int $typeId) use ($contributors, $byType): array {
			$out = [];
			foreach ($contributors[$typeId] ?? [$typeId] as $cid) {
				foreach ($byType[$cid] ?? [] as $r) {
					$out[] = $r;
				}
			}
			return $out;
		};
		$types = [];
		$states = [];
		foreach ($allTypes as $type) {
			if (!$type->getRequired()) {
				continue;
			}
			$typeRecords = $pool($type->getId());
			$res = $this->rules->typeState(
				array_map(static fn ($r) => ['attended_date' => $r->getAttendedDate()], $typeRecords),
				$type->getValidityMonths(), $at, $warnDays
			);
			$types[] = [
				'type_id' => $type->getId(),
				'name' => $type->getName(),
				'state' => $res['state'],
				'attended' => $res['attended'],
				'expires' => $res['expires'],
				'records' => array_values(array_filter(array_map(function ($r) use ($type, $at, $warnDays) {
					$record = $this->recordDetails($r);
					$status = $this->rules->typeState([$record], $type->getValidityMonths(), $at, $warnDays);
					return $record + ['state' => $status['state'], 'expires' => $status['expires']];
				}, $typeRecords), static fn (array $r): bool => in_array($r['state'], ['ok', 'warn'], true))),
			];
			$states[] = $res['state'];
		}
		$hours = $this->hoursStatus($person, $at);
		foreach ($hours as $check) {
			$states[] = $check['state'];
		}
		$fz = $this->fzStatus($person, $at);
		if ($this->fzRequired()) {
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

	private function recordDetails(\OCA\LeiterrundeSchulungen\Db\TrainingRecord $record): array {
		return [
			'id' => $record->getId(),
			'type_id' => $record->getTypeId(),
			'title' => $record->getTitle(),
			'attended_date' => $record->getAttendedDate(),
			'hours' => (float)$record->getHours(),
		];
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
			$checks[] = ['type_id' => $type->getId(), 'name' => $type->getName()]
				+ $this->rules->hoursState(
					$pool, $minHours,
					(int)$this->settings->get('hours_window_months'),
					$at, $warnDays
				);
		}
		return $checks;
	}

	/** @return array{state: string, issued: ?string, expires: ?string} */
	public function fzStatus(Person $person, \DateTimeImmutable $at): array {
		$warnDays = (int)$this->settings->get('warn_days');
		$latest = $this->fzMapper->findLatestForPerson($person->getId());
		return $this->rules->fzState(
			$latest?->getIssuedAt(),
			$latest?->getValidMonths() ?? 36,
			$at, $warnDays
		) + ['required' => $this->fzRequired()];
	}

	private function fzRequired(): bool {
		return $this->boolSetting(FzConfigService::REQUIRED_KEY);
	}

	private function fzRequiredForEvent(): bool {
		return $this->boolSetting(FzConfigService::REQUIRED_FOR_EVENT_KEY);
	}

	private function boolSetting(string $key): bool {
		$value = strtolower(trim($this->settings->get($key)));
		return !in_array($value, ['0', 'false', 'no', 'off'], true);
	}

	/**
	 * FZ-Status mit den für den Betrachter erlaubten Details.
	 * Eigene Daten und fz.read sehen alles; fz.expiry.read nur Status und Ablaufdatum.
	 * @return array{state: string, issued?: ?string, expires?: ?string}
	 */
	public function fzForViewer(Person $person, \DateTimeImmutable $at, bool $own, bool $fzRead, bool $fzExpiryRead): array {
		$fz = $this->fzStatus($person, $at);
		if ($own || $fzRead) {
			return $fz;
		}
		if ($fzExpiryRead) {
			return ['state' => $fz['state'], 'expires' => $fz['expires'], 'required' => $fz['required']];
		}
		return ['state' => $fz['state'], 'required' => $fz['required']];
	}

	public function betreuerCheckById(int $personId, \DateTimeImmutable $at, bool $fzDetails): array {
		$person = $this->personMapper->find($personId);
		return $this->betreuerCheck($person, $at, $fzDetails);
	}

	/**
	 * Betreuer-Check: required_for_event Typen + FZ.
	 * @param bool $fzDetails ob FZ-Daten (Daten statt nur Status) gezeigt werden dürfen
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
		foreach ($allTypes as $type) {
			if (!$type->getRequiredForEvent()) {
				continue;
			}
			$typeRecords = [];
			foreach ($contributors[$type->getId()] ?? [$type->getId()] as $cid) {
				foreach ($byType[$cid] ?? [] as $r) {
					$typeRecords[] = $r;
				}
			}
			$res = $this->rules->typeState(
				array_map(static fn ($r) => ['attended_date' => $r->getAttendedDate()], $typeRecords),
				$type->getValidityMonths(), $at, $warnDays
			);
			$types[] = [
				'type_id' => $type->getId(),
				'name' => $type->getName(),
				'state' => $res['state'],
				'expires' => $res['expires'],
			];
			$states[] = $res['state'];
		}
		$fz = $this->fzStatus($person, $at);
		if ($this->fzRequiredForEvent()) {
			$states[] = $fz['state'];
		}
		$fzOut = ['state' => $fz['state'], 'required_for_event' => $this->fzRequiredForEvent()];
		if ($fzDetails) {
			$fzOut['issued'] = $fz['issued'];
			$fzOut['expires'] = $fz['expires'];
		}
		return [
			'person_id' => $person->getId(),
			'date' => $at->format('Y-m-d'),
			'types' => $types,
			'fz' => $fzOut,
			'overall' => $this->rules->overall($states),
		];
	}

	/**
	 * Statusmatrix für alle Personen in scope_statuses.
	 * @param bool $fzExpiry ob das FZ-Ablaufdatum mit ausgegeben werden darf
	 * @return array<int, array>
	 */
	public function statusMatrix(\DateTimeImmutable $at, bool $fzExpiry = false): array {
		$persons = $this->personMapper->findByStatuses(array_map('trim', explode(',', $this->settings->get('scope_statuses'))));
		$out = [];
		foreach ($persons as $p) {
			$status = $this->personStatus($p, $at);
			$fzOut = ['state' => $status['fz']['state'], 'required' => $status['fz']['required'] ?? true];
			if ($fzExpiry) {
				$fzOut['expires'] = $status['fz']['expires'];
			}
			$out[] = [
				'person' => [
					'id' => $p->getId(),
					'first_name' => $p->getFirstName(),
					'last_name' => $p->getLastName(),
					'status' => $p->getStatus(),
				],
				'types' => $status['types'],
				'hours' => $status['hours'],
				'fz' => $fzOut,
				'overall' => $status['overall'],
			];
		}
		return $out;
	}
}
