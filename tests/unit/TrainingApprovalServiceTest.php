<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCA\LeiterrundeSchulungen\Service\TrainingApprovalService;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

class TrainingApprovalServiceTest extends TestCase {
	private PermissionService $perm;
	private IUserManager $users;
	private IGroupManager $groups;
	private TrainingApprovalService $service;

	protected function setUp(): void {
		$this->perm = $this->createMock(PermissionService::class);
		$this->users = $this->createMock(IUserManager::class);
		$this->groups = $this->createMock(IGroupManager::class);
		$this->service = new TrainingApprovalService($this->perm, $this->users, $this->groups);
	}

	private function type(array $lists): TrainingType {
		$t = new TrainingType();
		$t->setApproverUsers(json_encode($lists['approver_users'] ?? []));
		$t->setApproverGroups(json_encode($lists['approver_groups'] ?? []));
		$t->setViewerUsers(json_encode($lists['viewer_users'] ?? []));
		$t->setViewerGroups(json_encode($lists['viewer_groups'] ?? []));
		$t->setEditorUsers(json_encode($lists['editor_users'] ?? []));
		$t->setEditorGroups(json_encode($lists['editor_groups'] ?? []));
		return $t;
	}

	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	public function testEmptyAccessListsGrantNobody(): void {
		$type = $this->type([]);
		$this->users->expects($this->never())->method('get');
		$this->assertFalse($this->service->canApproveType($type, 'u1'));
		$this->assertFalse($this->service->canEditType($type, 'u1'));
		$this->assertFalse($this->service->canViewType($type, 'u1'));
	}

	public function testConfiguredDirectUserCanApprove(): void {
		$this->users->method('get')->with('u1')->willReturn($this->user('u1'));
		$this->assertTrue($this->service->canApproveType($this->type(['approver_users' => ['u1']]), 'u1'));
	}

	public function testConfiguredGroupMemberCanApprove(): void {
		$user = $this->user('u1');
		$this->users->method('get')->with('u1')->willReturn($user);
		$this->groups->method('getUserGroupIds')->with($user)->willReturn(['leiterrunde_kinderschutz']);
		$this->assertTrue($this->service->canApproveType($this->type(['approver_groups' => ['leiterrunde_kinderschutz']]), 'u1'));
	}

	public function testUnlistedUserCannotApprove(): void {
		$user = $this->user('u2');
		$this->users->method('get')->with('u2')->willReturn($user);
		$this->groups->method('getUserGroupIds')->with($user)->willReturn(['other']);
		$this->assertFalse($this->service->canApproveType($this->type([
			'approver_users' => ['u1'],
			'approver_groups' => ['leiterrunde_kinderschutz'],
		]), 'u2'));
	}

	public function testViewerEditorAndApproverRolesAreDistinct(): void {
		$this->users->method('get')->willReturnCallback(fn (?string $uid) => $uid === null ? null : $this->user($uid));
		$this->groups->method('getUserGroupIds')->willReturn([]);
		$type = $this->type([
			'viewer_users' => ['viewer'],
			'editor_users' => ['editor'],
			'approver_users' => ['approver'],
		]);
		$this->assertTrue($this->service->canViewType($type, 'viewer'));
		$this->assertFalse($this->service->canEditType($type, 'viewer'));
		$this->assertFalse($this->service->canApproveType($type, 'viewer'));

		$this->assertTrue($this->service->canViewType($type, 'editor'));
		$this->assertTrue($this->service->canEditType($type, 'editor'));
		$this->assertFalse($this->service->canApproveType($type, 'editor'));

		$this->assertTrue($this->service->canViewType($type, 'approver'));
		$this->assertFalse($this->service->canEditType($type, 'approver'));
		$this->assertTrue($this->service->canApproveType($type, 'approver'));
	}


	public function testViewerRecipientsUnionAllAccessRolesWithoutDuplicates(): void {
		$type = $this->type([
			'viewer_users' => ['viewer', 'shared'],
			'editor_users' => ['editor', 'shared'],
			'approver_users' => ['approver'],
			'viewer_groups' => ['viewers'],
			'editor_groups' => ['editors', 'shared-group'],
			'approver_groups' => ['approvers', 'shared-group'],
		]);
		$this->assertSame(
			['users' => ['viewer', 'shared', 'editor', 'approver'], 'groups' => ['viewers', 'editors', 'shared-group', 'approvers']],
			$this->service->viewerRecipients($type)
		);
		$this->assertSame(
			['users' => ['approver'], 'groups' => ['approvers', 'shared-group']],
			$this->service->approverRecipients($type)
		);
	}

	public function testMalformedStoredListFailsClosed(): void {
		$type = $this->type([]);
		$type->setApproverUsers('{broken');
		$this->users->method('get')->with('u1')->willReturn($this->user('u1'));
		$this->groups->method('getUserGroupIds')->willReturn([]);
		$this->assertFalse($this->service->canApproveType($type, 'u1'));
	}

	public function testNormalizerDeduplicatesAndValidatesUsers(): void {
		$u = $this->user('u1');
		$this->users->method('get')->willReturnMap([['u1', $u], ['u2', $this->user('u2')]]);
		$this->assertSame(['u1', 'u2'], $this->service->normalizeUsers([' u1 ', 'u1', 'u2']));
	}

	public function testUnknownUserRejectedBeforeSave(): void {
		$this->users->method('get')->with('missing')->willReturn(null);
		$this->expectException(ApiException::class);
		$this->service->normalizeUsers(['missing']);
	}

	public function testUnknownGroupRejectedBeforeSave(): void {
		$this->groups->method('groupExists')->with('missing')->willReturn(false);
		$this->expectException(ApiException::class);
		$this->service->normalizeGroups(['missing']);
	}

	public function testAccessListIsBounded(): void {
		$this->expectException(ApiException::class);
		$this->service->normalizeGroups(array_fill(0, TrainingApprovalService::MAX_APPROVERS + 1, 'g'));
	}
}
