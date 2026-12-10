<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests\Unit;

use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Controller\Api\FzController;
use OCA\LeiterrundeSchulungen\Db\FzRecord;
use OCA\LeiterrundeSchulungen\Db\FzRecordMapper;
use OCA\LeiterrundeSchulungen\Service\FzConfigService;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FzControllerTest extends TestCase {
	/** @param array<string, object> $mocks */
	private function controller(array $mocks): FzController {
		$make = function (string $class) use ($mocks): object {
			return $mocks[$class] ?? $this->createMock($class);
		};
		return new FzController(
			$make(IRequest::class),
			$make(LoggerInterface::class),
			$make(PermissionService::class),
			$make(FzRecordMapper::class),
			$make(AuditService::class),
			$make(FzConfigService::class),
			$make(IUserManager::class),
			$make(IGroupManager::class),
		);
	}

	private function config(array $overrides = []): array {
		return [
			'approver_users' => ['fz-admin'],
			'approver_groups' => ['fz-admins'],
			'default_valid_months' => 60,
			'required' => true,
			'required_for_event' => true,
		] + $overrides;
	}

	public function testConfigRedactsApproverPrincipalsWithoutEffectiveWrite(): void {
		$perm = $this->createMock(PermissionService::class);
		$perm->method('has')->willReturnCallback(static fn (string $cap): bool => $cap === 'fz.read');
		$fzConfig = $this->createMock(FzConfigService::class);
		$fzConfig->method('canWrite')->willReturn(false);
		$fzConfig->method('get')->willReturn($this->config());
		$data = $this->controller([
			PermissionService::class => $perm,
			FzConfigService::class => $fzConfig,
		])->config()->getData();
		$this->assertFalse($data['can_write']);
		$this->assertSame([], $data['approver_users']);
		$this->assertSame([], $data['approver_groups']);
		$this->assertSame(60, $data['default_valid_months']);
	}

	public function testCreateUsesConfiguredDefaultValidityAfterAuthorization(): void {
		$fzConfig = $this->createMock(FzConfigService::class);
		$fzConfig->expects($this->once())->method('requireWrite');
		$fzConfig->method('get')->willReturn($this->config(['approver_users' => [], 'approver_groups' => []]));
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('fz-admin');
		$perm = $this->createMock(PermissionService::class);
		$perm->method('requireLoggedIn')->willReturn($user);
		$mapper = $this->createMock(FzRecordMapper::class);
		$mapper->expects($this->once())->method('insert')
			->with($this->callback(static fn (FzRecord $record): bool => $record->getValidMonths() === 60))
			->willReturnCallback(static function (FzRecord $record): FzRecord {
				$record->setId(5);
				return $record;
			});
		$response = $this->controller([
			FzConfigService::class => $fzConfig,
			PermissionService::class => $perm,
			FzRecordMapper::class => $mapper,
		])->create(7, '2026-01-15');
		$this->assertSame(201, $response->getStatus());
		$this->assertSame(60, $response->getData()['valid_months']);
	}

	public function testUpdateConfigIsAudited(): void {
		$before = $this->config();
		$after = $this->config(['required' => false]);
		$fzConfig = $this->createMock(FzConfigService::class);
		$fzConfig->expects($this->once())->method('requireWrite');
		$fzConfig->method('canWrite')->willReturn(true);
		$fzConfig->method('get')->willReturn($before);
		$fzConfig->expects($this->once())->method('update')->with([
			'approver_users' => ['fz-admin'],
			'approver_groups' => ['fz-admins'],
			'default_valid_months' => 60,
			'required' => false,
			'required_for_event' => true,
		])->willReturn($after);
		$audit = $this->createMock(AuditService::class);
		$audit->expects($this->once())->method('diff')->with('fz_config', 1, $before, $after);
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([
			'approver_users' => ['fz-admin'],
			'approver_groups' => ['fz-admins'],
			'default_valid_months' => 60,
			'required' => false,
			'required_for_event' => true,
		]);
		$response = $this->controller([
			IRequest::class => $request,
			FzConfigService::class => $fzConfig,
			AuditService::class => $audit,
		])->updateConfig();
		$this->assertSame(200, $response->getStatus());
		$this->assertTrue($response->getData()['can_write']);
	}
}
