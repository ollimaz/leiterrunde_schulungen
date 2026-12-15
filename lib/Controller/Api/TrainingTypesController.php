<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Controller\Api;

use OCA\Leiterrunde\AppInfo\Application;
use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\LeiterrundeSchulungen\Db\TrainingRecordMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Service\TrainingApprovalService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class TrainingTypesController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private TrainingTypeMapper $mapper,
		private TrainingRecordMapper $recordMapper,
		private TrainingApprovalService $approval,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private AuditService $audit,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('app.access');
			$canManage = $this->perm->has('training.types.write');
			return array_map(function ($t) use ($canManage) {
				$data = $t->jsonSerialize() + [
					'can_view' => $this->approval->canViewType($t),
					'can_edit' => $this->approval->canEditType($t),
					'can_approve' => $this->approval->canApproveType($t),
				];
				if (!$canManage) {
					unset($data['approver_users'], $data['approver_groups'], $data['viewer_users'], $data['viewer_groups'], $data['editor_users'], $data['editor_groups']);
				}
				return $data;
			}, $this->mapper->findAll());
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function approverOptions(?string $search = null): JSONResponse {
		return $this->wrap(function () use ($search) {
			$this->perm->require('training.types.write');
			$q = trim((string)$search);
			if ($q === '') {
				return ['users' => [], 'groups' => []];
			}
			$users = [];
			foreach ($this->userManager->searchDisplayName($q, 10) as $user) {
				$users[] = ['id' => $user->getUID(), 'label' => $user->getDisplayName()];
			}
			$groups = [];
			foreach ($this->groupManager->search($q, 10) as $group) {
				$groups[] = ['id' => $group->getGID(), 'label' => $group->getDisplayName()];
			}
			return ['users' => $users, 'groups' => $groups];
		});
	}

	#[NoAdminRequired]
	public function create(
		string $name,
		int $validity_months = 0,
		float $min_hours = 0,
		?int $parent_id = null,
		bool $required = false,
		bool $required_for_event = false,
		int $sort = 0,
		bool $active = true,
		bool $allow_own_submit = true,
		?array $form_config = null,
		?array $approver_users = null,
		?array $approver_groups = null,
		?array $viewer_users = null,
		?array $viewer_groups = null,
		?array $editor_users = null,
		?array $editor_groups = null,
	): JSONResponse {
		return $this->wrap(function () use ($name, $validity_months, $min_hours, $parent_id, $required, $required_for_event, $sort, $active, $allow_own_submit, $form_config, $approver_users, $approver_groups, $viewer_users, $viewer_groups, $editor_users, $editor_groups) {
			$this->perm->require('training.types.write');
			if (trim($name) === '' || $validity_months < 0 || !is_finite($min_hours) || $min_hours < 0 || $min_hours > 9999.99) {
				throw new ApiException('Name required, validity >= 0, min_hours between 0 and 9999.99', 422);
			}
			if ($parent_id !== null) {
				$this->mapper->find($parent_id);
			}
			$t = new TrainingType();
			$t->setName(trim($name));
			$t->setValidityMonths($validity_months);
			$t->setMinHours(number_format($min_hours, 2, '.', ''));
			$t->setParentId($parent_id);
			$t->setRequired($required);
			$t->setRequiredForEvent($required_for_event);
			$t->setSort($sort);
			$t->setActive($active);
			$t->setAllowOwnSubmit($allow_own_submit);
			$t->setFormConfig($this->encodeFormConfig($form_config));
			$this->setAccessLists($t, [
				'approver_users' => $approver_users,
				'approver_groups' => $approver_groups,
				'viewer_users' => $viewer_users,
				'viewer_groups' => $viewer_groups,
				'editor_users' => $editor_users,
				'editor_groups' => $editor_groups,
			]);
			$t = $this->mapper->insert($t);
			$this->audit->diff('training_type', $t->getId(), null, ['_action' => 'created'] + $t->jsonSerialize());
			return new JSONResponse($t->jsonSerialize(), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function update(
		int $id,
		?string $name = null,
		?int $validity_months = null,
		?float $min_hours = null,
		?int $parent_id = null,
		?bool $required = null,
		?bool $required_for_event = null,
		?int $sort = null,
		?bool $active = null,
		?bool $allow_own_submit = null,
		?array $form_config = null,
		?array $approver_users = null,
		?array $approver_groups = null,
		?array $viewer_users = null,
		?array $viewer_groups = null,
		?array $editor_users = null,
		?array $editor_groups = null,
	): JSONResponse {
		return $this->wrap(function () use ($id, $name, $validity_months, $min_hours, $parent_id, $required, $required_for_event, $sort, $active, $allow_own_submit, $form_config, $approver_users, $approver_groups, $viewer_users, $viewer_groups, $editor_users, $editor_groups) {
			$this->perm->require('training.types.write');
			$t = $this->mapper->find($id);
			$before = $t->jsonSerialize();
			if ($name !== null) {
				$t->setName(trim($name));
			}
			if ($validity_months !== null) {
				$t->setValidityMonths($validity_months);
			}
			if ($min_hours !== null) {
				if (!is_finite($min_hours) || $min_hours < 0 || $min_hours > 9999.99) {
					throw new ApiException('min_hours must be between 0 and 9999.99', 422);
				}
				$t->setMinHours(number_format($min_hours, 2, '.', ''));
			}
			// PATCH semantics: omitted leaves the value, explicit null clears it.
			if (array_key_exists('parent_id', $this->request->getParams())) {
				$this->assertNoCycle($id, $parent_id);
				$t->setParentId($parent_id);
			}
			if ($required !== null) {
				$t->setRequired($required);
			}
			if ($required_for_event !== null) {
				$t->setRequiredForEvent($required_for_event);
			}
			if ($sort !== null) {
				$t->setSort($sort);
			}
			if ($active !== null) {
				$t->setActive($active);
			}
			if ($allow_own_submit !== null) {
				$t->setAllowOwnSubmit($allow_own_submit);
			}
			if (array_key_exists('form_config', $this->request->getParams())) {
				$t->setFormConfig($this->encodeFormConfig($form_config));
			}
			$this->patchAccessLists($t, [
				'approver_users' => $approver_users,
				'approver_groups' => $approver_groups,
				'viewer_users' => $viewer_users,
				'viewer_groups' => $viewer_groups,
				'editor_users' => $editor_users,
				'editor_groups' => $editor_groups,
			]);
			if ($t->getName() === '' || $t->getValidityMonths() < 0) {
				throw new ApiException('Invalid data', 422);
			}
			$t = $this->mapper->update($t);
			$this->audit->diff('training_type', $t->getId(), $before, $t->jsonSerialize());
			return $t->jsonSerialize();
		});
	}

	private function encodeFormConfig(?array $config): string {
		try {
			return json_encode(TrainingType::normalizeFormConfig($config ?? []), JSON_THROW_ON_ERROR);
		} catch (\InvalidArgumentException) {
			throw new ApiException('Invalid form configuration', 422);
		}
	}

	/** @param array<string, ?array> $lists */
	private function setAccessLists(TrainingType $type, array $lists): void {
		foreach ($lists as $key => $value) {
			$encoded = json_encode(
				str_ends_with($key, '_users') ? $this->approval->normalizeUsers($value ?? []) : $this->approval->normalizeGroups($value ?? []),
				JSON_THROW_ON_ERROR
			);
			match ($key) {
				'approver_users' => $type->setApproverUsers($encoded),
				'approver_groups' => $type->setApproverGroups($encoded),
				'viewer_users' => $type->setViewerUsers($encoded),
				'viewer_groups' => $type->setViewerGroups($encoded),
				'editor_users' => $type->setEditorUsers($encoded),
				'editor_groups' => $type->setEditorGroups($encoded),
			};
		}
	}

	/** @param array<string, ?array> $lists */
	private function patchAccessLists(TrainingType $type, array $lists): void {
		$params = $this->request->getParams();
		$present = [];
		foreach ($lists as $key => $value) {
			if (array_key_exists($key, $params)) {
				$present[$key] = $value;
			}
		}
		$this->setAccessLists($type, $present);
	}

	/** Walking up from $parentId must never reach $id again; also validates existence. */
	private function assertNoCycle(int $id, ?int $parentId): void {
		$seen = [$id => true];
		while ($parentId !== null) {
			if (isset($seen[$parentId])) {
				throw new ApiException('Hierarchy must not contain cycles', 422);
			}
			$seen[$parentId] = true;
			$parentId = $this->mapper->find($parentId)->getParentId();
		}
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('training.types.write');
			$t = $this->mapper->find($id);
			if ($this->recordMapper->hasRecordsForType($id)) {
				throw new ApiException('Type is used by records; deactivate it instead', 409);
			}
			$this->mapper->delete($t);
			$this->audit->diff('training_type', $id, $t->jsonSerialize(), ['_action' => 'deleted']);
			return ['ok' => true];
		});
	}
}
