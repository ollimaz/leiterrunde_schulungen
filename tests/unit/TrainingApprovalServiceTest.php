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

	private function type(?string $users, ?string $groups): TrainingType {
		$t = new TrainingType();
		$t->setApproverUsers($users);
		$t->setApproverGroups($groups);
		return $t;
	}

	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	public function testUnrestrictedTypeUsesOnlyGlobalApprovalCapability(): void {
		$this->perm->method('has')->with('training.records.approve', 'u1')->willReturn(true);
		$this->users->expects($this->never())->method('get');
		$this->assertTrue($this->service->canApproveType($this->type(null, null), 'u1'));
	}

	public function testDirectUserMustStillHaveGlobalApprovalCapability(): void {
		$this->perm->method('has')->willReturn(false);
		$this->users->expects($this->never())->method('get');
		$this->assertFalse($this->service->canApproveType($this->type('["u1"]', null), 'u1'));
	}

	public function testConfiguredDirectUserCanApprove(): void {
		$this->perm->method('has')->willReturn(true);
		$this->users->method('get')->with('u1')->willReturn($this->user('u1'));
		$this->assertTrue($this->service->canApproveType($this->type('["u1"]', null), 'u1'));
	}

	public function testConfiguredGroupMemberCanApprove(): void {
		$this->perm->method('has')->willReturn(true);
		$user = $this->user('u1');
		$this->users->method('get')->with('u1')->willReturn($user);
		$this->groups->method('getUserGroupIds')->with($user)->willReturn(['leiterrunde_kinderschutz']);
		$this->assertTrue($this->service->canApproveType($this->type(null, '["leiterrunde_kinderschutz"]'), 'u1'));
	}

	public function testOtherGlobalApproverCannotApproveRestrictedType(): void {
		$this->perm->method('has')->willReturn(true);
		$user = $this->user('u2');
		$this->users->method('get')->with('u2')->willReturn($user);
		$this->groups->method('getUserGroupIds')->with($user)->willReturn(['other']);
		$this->assertFalse($this->service->canApproveType($this->type('["u1"]', '["leiterrunde_kinderschutz"]'), 'u2'));
	}

	public function testMalformedStoredRestrictionFailsClosed(): void {
		$this->perm->method('has')->willReturn(true);
		$this->users->method('get')->with('u1')->willReturn($this->user('u1'));
		$this->groups->method('getUserGroupIds')->willReturn([]);
		$this->assertFalse($this->service->canApproveType($this->type('{broken', null), 'u1'));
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

	public function testApproverListIsBounded(): void {
		$this->expectException(ApiException::class);
		$this->service->normalizeGroups(array_fill(0, TrainingApprovalService::MAX_APPROVERS + 1, 'g'));
	}
}
