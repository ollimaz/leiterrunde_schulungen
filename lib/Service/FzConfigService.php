<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Exception\ForbiddenException;

class FzConfigService {
	public const USERS_KEY = 'fz_approver_users';
	public const GROUPS_KEY = 'fz_approver_groups';
	public const VALIDITY_KEY = 'fz_default_valid_months';
	public const REQUIRED_KEY = 'fz_required';
	public const REQUIRED_FOR_EVENT_KEY = 'fz_required_for_event';

	public function __construct(
		private ModuleConfigService $settings,
		private TrainingApprovalService $approval,
	) {
	}

	/** @return array{approver_users: string[], approver_groups: string[], default_valid_months: int, required: bool, required_for_event: bool} */
	public function get(): array {
		$validMonths = (int)$this->settings->get(self::VALIDITY_KEY);
		return [
			'approver_users' => self::decodeIdList($this->settings->get(self::USERS_KEY)),
			'approver_groups' => self::decodeIdList($this->settings->get(self::GROUPS_KEY)),
			'default_valid_months' => in_array($validMonths, [36, 60], true) ? $validMonths : 36,
			'required' => $this->boolSetting(self::REQUIRED_KEY),
			'required_for_event' => $this->boolSetting(self::REQUIRED_FOR_EVENT_KEY),
		];
	}

	/**
	 * @param array{approver_users: mixed, approver_groups: mixed, default_valid_months: mixed, required: mixed, required_for_event: mixed} $input
	 * @return array{approver_users: string[], approver_groups: string[], default_valid_months: int, required: bool, required_for_event: bool}
	 */
	public function update(array $input): array {
		foreach (['approver_users', 'approver_groups'] as $key) {
			if (!is_array($input[$key] ?? null)) {
				throw new ApiException('Invalid FZ approver configuration', 422);
			}
		}
		foreach (['required', 'required_for_event'] as $key) {
			if (!is_bool($input[$key] ?? null)) {
				throw new ApiException('Invalid FZ requiredness configuration', 422);
			}
		}
		$validMonths = $input['default_valid_months'] ?? null;
		if (!is_int($validMonths) || !in_array($validMonths, [36, 60], true)) {
			throw new ApiException('Validity must be 36 or 60 months', 422);
		}
		$users = $this->approval->normalizeUsers($input['approver_users']);
		$groups = $this->approval->normalizeGroups($input['approver_groups']);
		$this->settings->set(self::USERS_KEY, json_encode($users, JSON_THROW_ON_ERROR));
		$this->settings->set(self::GROUPS_KEY, json_encode($groups, JSON_THROW_ON_ERROR));
		$this->settings->set(self::VALIDITY_KEY, (string)$validMonths);
		$this->settings->set(self::REQUIRED_KEY, $input['required'] ? '1' : '0');
		$this->settings->set(self::REQUIRED_FOR_EVENT_KEY, $input['required_for_event'] ? '1' : '0');
		return $this->get();
	}

	public function canWrite(?string $uid = null): bool {
		$config = $this->get();
		return $this->approval->canApproveRestriction(
			$config['approver_users'],
			$config['approver_groups'],
			'fz.write',
			$uid,
		);
	}

	/** @throws ForbiddenException */
	public function requireWrite(): void {
		if (!$this->canWrite()) {
			throw new ForbiddenException('No permission for certificates of conduct');
		}
	}

	private function boolSetting(string $key): bool {
		$value = strtolower(trim($this->settings->get($key)));
		return !in_array($value, ['0', 'false', 'no', 'off'], true);
	}

	/** @return string[] */
	private static function decodeIdList(?string $json): array {
		if ($json === null || $json === '') {
			return [];
		}
		$decoded = json_decode($json, true);
		if (!is_array($decoded) || !array_is_list($decoded) || count(array_filter($decoded, 'is_string')) !== count($decoded)) {
			return ["\0invalid-approver-list"];
		}
		return $decoded;
	}
}
