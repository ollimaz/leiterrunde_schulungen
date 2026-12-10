<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Service\FzConfigService;
use OCA\LeiterrundeSchulungen\Service\ModuleConfigService;
use OCA\LeiterrundeSchulungen\Service\TrainingApprovalService;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

class FzConfigServiceTest extends TestCase {
	private PermissionService $perm;
	private IUserManager $users;
	private IGroupManager $groups;

	protected function setUp(): void {
		$this->perm = $this->createMock(PermissionService::class);
		$this->users = $this->createMock(IUserManager::class);
		$this->groups = $this->createMock(IGroupManager::class);
	}

	/** @return array{0: FzConfigService, 1: \ArrayObject<string, string>} */
	private function service(array $initial = []): array {
		$store = new \ArrayObject($initial);
		$settings = $this->createMock(ModuleConfigService::class);
		$settings->method('get')->willReturnCallback(static fn (string $key): string => $store[$key] ?? '');
		$settings->method('set')->willReturnCallback(static function (string $key, string $value) use ($store): void {
			$store[$key] = $value;
		});
		$approval = new TrainingApprovalService($this->perm, $this->users, $this->groups);
		return [new FzConfigService($settings, $approval), $store];
	}

	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	public function testUnrestrictedFzWriteUsesOnlyGlobalCapability(): void {
		[$service] = $this->service();
		$this->perm->method('has')->with('fz.write', 'u1')->willReturn(true);
		$this->users->expects($this->never())->method('get');
		$this->assertTrue($service->canWrite('u1'));
	}

	public function testConfiguredUserMustAlsoHaveGlobalFzWriteCapability(): void {
		[$service] = $this->service([FzConfigService::USERS_KEY => '["u1"]']);
		$this->perm->method('has')->willReturn(false);
		$this->users->expects($this->never())->method('get');
		$this->assertFalse($service->canWrite('u1'));
	}

	public function testConfiguredUserCanWriteAndOtherGlobalWriterCannot(): void {
		[$service] = $this->service([FzConfigService::USERS_KEY => '["u1"]']);
		$this->perm->method('has')->willReturn(true);
		$this->users->method('get')->willReturnMap([
			['u1', $this->user('u1')],
			['u2', $this->user('u2')],
		]);
		$this->groups->method('getUserGroupIds')->willReturn([]);
		$this->assertTrue($service->canWrite('u1'));
		$this->assertFalse($service->canWrite('u2'));
	}

	public function testConfiguredGroupMemberCanWrite(): void {
		[$service] = $this->service([FzConfigService::GROUPS_KEY => '["fz-admins"]']);
		$this->perm->method('has')->willReturn(true);
		$user = $this->user('u1');
		$this->users->method('get')->with('u1')->willReturn($user);
		$this->groups->method('getUserGroupIds')->with($user)->willReturn(['fz-admins']);
		$this->assertTrue($service->canWrite('u1'));
	}

	public function testMalformedStoredRestrictionFailsClosed(): void {
		[$service] = $this->service([FzConfigService::USERS_KEY => '{broken']);
		$this->perm->method('has')->willReturn(true);
		$this->users->method('get')->with('u1')->willReturn($this->user('u1'));
		$this->groups->method('getUserGroupIds')->willReturn([]);
		$this->assertFalse($service->canWrite('u1'));
	}

	public function testUpdateNormalizesAndStoresConfiguration(): void {
		[$service, $store] = $this->service();
		$this->users->method('get')->with('u1')->willReturn($this->user('u1'));
		$this->groups->method('groupExists')->with('fz-admins')->willReturn(true);
		$config = $service->update([
			'approver_users' => [' u1 ', 'u1'],
			'approver_groups' => ['fz-admins'],
			'default_valid_months' => 60,
			'required' => false,
			'required_for_event' => true,
		]);
		$this->assertSame(['u1'], $config['approver_users']);
		$this->assertSame(['fz-admins'], $config['approver_groups']);
		$this->assertSame(60, $config['default_valid_months']);
		$this->assertFalse($config['required']);
		$this->assertTrue($config['required_for_event']);
		$this->assertSame('["u1"]', $store[FzConfigService::USERS_KEY]);
		$this->assertSame('0', $store[FzConfigService::REQUIRED_KEY]);
	}

	public function testUpdateRejectsInvalidDefaultValidity(): void {
		[$service] = $this->service();
		$this->expectException(ApiException::class);
		$service->update([
			'approver_users' => [],
			'approver_groups' => [],
			'default_valid_months' => 12,
			'required' => true,
			'required_for_event' => true,
		]);
	}
}
