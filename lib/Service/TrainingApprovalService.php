<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Exception\ForbiddenException;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCP\IGroupManager;
use OCP\IUserManager;

class TrainingApprovalService {
	public const MAX_APPROVERS = 100;

	public function __construct(
		private PermissionService $perm,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
	) {
	}

	/**
	 * Type restrictions narrow the existing approval capability; they never grant
	 * approval to someone who does not hold training.records.approve.
	 */
	public function canApproveType(TrainingType $type, ?string $uid = null): bool {
		return $this->canApproveRestriction($type->approverUsers(), $type->approverGroups(), 'training.records.approve', $uid);
	}

	/**
	 * Restrictions narrow the given capability; they never grant it by themselves.
	 * @param string[] $users
	 * @param string[] $groups
	 */
	public function canApproveRestriction(array $users, array $groups, string $capability, ?string $uid = null): bool {
		if (!$this->perm->has($capability, $uid)) {
			return false;
		}
		if ($users === [] && $groups === []) {
			return true;
		}
		$user = $uid === null ? $this->perm->requireLoggedIn() : $this->userManager->get($uid);
		if ($user === null) {
			return false;
		}
		if (in_array($user->getUID(), $users, true)) {
			return true;
		}
		return array_intersect($this->groupManager->getUserGroupIds($user), $groups) !== [];
	}

	/** @throws ForbiddenException */
	public function requireForType(TrainingType $type): void {
		if (!$this->canApproveType($type)) {
			throw new ForbiddenException('No permission for this training type');
		}
	}

	/**
	 * @return array{0: string, 1: string} JSON-encoded unique user and group ids
	 */
	public function normalizeApprovers(?array $users, ?array $groups): array {
		return [
			json_encode($this->normalizeUsers($users ?? []), JSON_THROW_ON_ERROR),
			json_encode($this->normalizeGroups($groups ?? []), JSON_THROW_ON_ERROR),
		];
	}

	/** @return string[] */
	public function normalizeUsers(array $users): array {
		$users = $this->normalizeIds($users, 'user');
		foreach ($users as $uid) {
			if ($this->userManager->get($uid) === null) {
				throw new ApiException('Unknown approver user: %s', 422, [$uid]);
			}
		}
		return $users;
	}

	/** @return string[] */
	public function normalizeGroups(array $groups): array {
		$groups = $this->normalizeIds($groups, 'group');
		foreach ($groups as $gid) {
			if (!$this->groupManager->groupExists($gid)) {
				throw new ApiException('Unknown approver group: %s', 422, [$gid]);
			}
		}
		return $groups;
	}

	/** @return string[] */
	private function normalizeIds(array $ids, string $label): array {
		if (count($ids) > self::MAX_APPROVERS) {
			if ($label === 'user') {
				throw new ApiException('Too many approver users', 422);
			}
			throw new ApiException('Too many approver groups', 422);
		}
		$out = [];
		foreach ($ids as $id) {
			if (!is_string($id)) {
				$this->throwInvalidApprover($label);
			}
			$id = trim($id);
			if ($id === '' || mb_strlen($id) > 191) {
				$this->throwInvalidApprover($label);
			}
			$out[$id] = true;
		}
		return array_keys($out);
	}

	private function throwInvalidApprover(string $label): never {
		if ($label === 'user') {
			throw new ApiException('Invalid approver user', 422);
		}
		throw new ApiException('Invalid approver group', 422);
	}
}
