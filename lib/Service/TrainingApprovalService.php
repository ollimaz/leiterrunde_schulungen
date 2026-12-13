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
use OCP\IUser;
use OCP\IUserManager;

class TrainingApprovalService {
	public const MAX_APPROVERS = 100;

	public function __construct(
		private PermissionService $perm,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
	) {
	}

	/** Editors and approvers implicitly receive read access because their work requires it. */
	public function canViewType(TrainingType $type, ?string $uid = null): bool {
		return $this->inAccessList($type->viewerUsers(), $type->viewerGroups(), $uid)
			|| $this->canEditType($type, $uid)
			|| $this->canApproveType($type, $uid);
	}

	public function canEditType(TrainingType $type, ?string $uid = null): bool {
		return $this->inAccessList($type->editorUsers(), $type->editorGroups(), $uid);
	}

	public function canApproveType(TrainingType $type, ?string $uid = null): bool {
		return $this->inAccessList($type->approverUsers(), $type->approverGroups(), $uid);
	}

	/** @throws ForbiddenException */
	public function requireViewForType(TrainingType $type): void {
		if (!$this->canViewType($type)) {
			throw new ForbiddenException('No permission for this training type');
		}
	}

	/** @throws ForbiddenException */
	public function requireEditForType(TrainingType $type): void {
		if (!$this->canEditType($type)) {
			throw new ForbiddenException('No permission for this training type');
		}
	}

	/** @throws ForbiddenException */
	public function requireForType(TrainingType $type): void {
		if (!$this->canApproveType($type)) {
			throw new ForbiddenException('No permission for this training type');
		}
	}

	/**
	 * Principals allowed to view a type. Editors and approvers are included because
	 * those roles imply view access.
	 * @return array{users: string[], groups: string[]}
	 */
	public function viewerRecipients(TrainingType $type): array {
		return $this->recipients(
			[$type->viewerUsers(), $type->editorUsers(), $type->approverUsers()],
			[$type->viewerGroups(), $type->editorGroups(), $type->approverGroups()],
		);
	}

	/** @return array{users: string[], groups: string[]} */
	public function approverRecipients(TrainingType $type): array {
		return $this->recipients([$type->approverUsers()], [$type->approverGroups()]);
	}

	/**
	 * @param string[][] $userLists
	 * @param string[][] $groupLists
	 * @return array{users: string[], groups: string[]}
	 */
	private function recipients(array $userLists, array $groupLists): array {
		$users = [];
		foreach ($userLists as $list) {
			foreach ($list as $uid) {
				$users[$uid] = true;
			}
		}
		$groups = [];
		foreach ($groupLists as $list) {
			foreach ($list as $gid) {
				$groups[$gid] = true;
			}
		}
		return ['users' => array_keys($users), 'groups' => array_keys($groups)];
	}

	/**
	 * @param string[] $users
	 * @param string[] $groups
	 */
	private function inAccessList(array $users, array $groups, ?string $uid): bool {
		if ($users === [] && $groups === []) {
			return false;
		}
		$user = $this->resolveUser($uid);
		if ($user === null) {
			return false;
		}
		if (in_array($user->getUID(), $users, true)) {
			return true;
		}
		return array_intersect($this->groupManager->getUserGroupIds($user), $groups) !== [];
	}

	private function resolveUser(?string $uid): ?IUser {
		if ($uid !== null) {
			return $this->userManager->get($uid);
		}
		try {
			return $this->perm->requireLoggedIn();
		} catch (ForbiddenException) {
			return null;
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
				throw new ApiException('Unknown user: %s', 422, [$uid]);
			}
		}
		return $users;
	}

	/** @return string[] */
	public function normalizeGroups(array $groups): array {
		$groups = $this->normalizeIds($groups, 'group');
		foreach ($groups as $gid) {
			if (!$this->groupManager->groupExists($gid)) {
				throw new ApiException('Unknown group: %s', 422, [$gid]);
			}
		}
		return $groups;
	}

	/** @return string[] */
	private function normalizeIds(array $ids, string $label): array {
		if (count($ids) > self::MAX_APPROVERS) {
			if ($label === 'user') {
				throw new ApiException('Too many users', 422);
			}
			throw new ApiException('Too many groups', 422);
		}
		$out = [];
		foreach ($ids as $id) {
			if (!is_string($id)) {
				$this->throwInvalidPrincipal($label);
			}
			$id = trim($id);
			if ($id === '' || mb_strlen($id) > 191) {
				$this->throwInvalidPrincipal($label);
			}
			$out[$id] = true;
		}
		return array_keys($out);
	}

	private function throwInvalidPrincipal(string $label): never {
		if ($label === 'user') {
			throw new ApiException('Invalid user', 422);
		}
		throw new ApiException('Invalid group', 422);
	}
}
