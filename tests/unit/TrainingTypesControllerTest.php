<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests\Unit;

use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Controller\Api\TrainingTypesController;
use OCA\LeiterrundeSchulungen\Db\TrainingRecordMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper;
use OCA\LeiterrundeSchulungen\Service\TrainingApprovalService;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TrainingTypesControllerTest extends TestCase {
	private function type(): TrainingType {
		$type = new TrainingType();
		$type->setId(7);
		$type->setName('Kinderschutz');
		$type->setApproverUsers('["alice"]');
		$type->setApproverGroups('["leitende"]');
		return $type;
	}

	private function controller(PermissionService $perm, TrainingTypeMapper $types, TrainingApprovalService $approval): TrainingTypesController {
		return new TrainingTypesController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$perm,
			$types,
			$this->createMock(TrainingRecordMapper::class),
			$approval,
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(AuditService::class),
		);
	}

	private function indexResponse(bool $canManage): array {
		$type = $this->type();
		$perm = $this->createMock(PermissionService::class);
		$perm->expects($this->once())->method('require')->with('app.access');
		$perm->method('has')->with('training.types.write')->willReturn($canManage);
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('findAll')->willReturn([$type]);
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->method('canApproveType')->with($type)->willReturn(true);

		$response = $this->controller($perm, $types, $approval)->index();
		$this->assertSame(200, $response->getStatus());
		return $response->getData();
	}

	public function testTypeIndexRedactsApproverPrincipalsForNonManagers(): void {
		$rows = $this->indexResponse(false);
		$this->assertTrue($rows[0]['can_approve']);
		$this->assertArrayNotHasKey('approver_users', $rows[0]);
		$this->assertArrayNotHasKey('approver_groups', $rows[0]);
	}

	public function testTypeIndexKeepsApproverPrincipalsForTypeManagers(): void {
		$rows = $this->indexResponse(true);
		$this->assertSame(['alice'], $rows[0]['approver_users']);
		$this->assertSame(['leitende'], $rows[0]['approver_groups']);
	}
}
