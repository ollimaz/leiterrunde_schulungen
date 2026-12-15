<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeSchulungen\Db\TrainingRecord;
use OCA\LeiterrundeSchulungen\Db\TrainingType;

class TrainingFormService {
	public static function validateRecord(TrainingType $type, TrainingRecord $record, bool $includeFile = false): void {
		self::validateValues($type, [
			'title' => $record->getTitle(),
			'organisation' => $record->getOrganisationId(),
			'hours' => $record->getHours(),
			'notes' => $record->getNotes(),
			'file' => $record->getFileId(),
		], $includeFile);
	}

	/** @param array<string, mixed> $values */
	public static function validateValues(TrainingType $type, array $values, bool $includeFile = false): void {
		$missing = self::missingRequiredFields($type, $values, $includeFile);
		if ($missing !== []) {
			throw new ApiException('Required form fields missing: %s', 422, [implode(', ', $missing)]);
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @return string[]
	 */
	public static function missingRequiredFields(TrainingType $type, array $values, bool $includeFile = false): array {
		$missing = [];
		foreach ($type->formConfig()['fields'] as $field => $mode) {
			if ($mode !== TrainingType::FORM_MODE_REQUIRED || ($field === 'file' && !$includeFile)) {
				continue;
			}
			if (self::isMissing($field, $values[$field] ?? null)) {
				$missing[] = $field;
			}
		}
		return $missing;
	}

	private static function isMissing(string $field, mixed $value): bool {
		return match ($field) {
			'title', 'notes' => trim((string)($value ?? '')) === '',
			'organisation', 'file' => !is_int($value) || $value <= 0,
			'hours' => !is_numeric($value) || (float)$value <= 0,
			default => false,
		};
	}
}
