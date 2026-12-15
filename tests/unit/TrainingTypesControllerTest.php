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
		$type->setViewerUsers('["bob"]');
		$type->setViewerGroups('["vorstand"]');
		$type->setEditorUsers('["carol"]');
		$type->setEditorGroups('["schulung"]');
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
		$approval->method('canViewType')->with($type)->willReturn(true);
		$approval->method('canEditType')->with($type)->willReturn(false);
		$approval->method('canApproveType')->with($type)->willReturn(true);

		$response = $this->controller($perm, $types, $approval)->index();
		$this->assertSame(200, $response->getStatus());
		return $response->getData();
	}

	public function testTypeIndexRedactsAccessPrincipalsForNonManagers(): void {
		$rows = $this->indexResponse(false);
		$this->assertTrue($rows[0]['can_view']);
		$this->assertFalse($rows[0]['can_edit']);
		$this->assertTrue($rows[0]['can_approve']);
		foreach (['approver_users', 'approver_groups', 'viewer_users', 'viewer_groups', 'editor_users', 'editor_groups'] as $key) {
			$this->assertArrayNotHasKey($key, $rows[0]);
		}
	}

	public function testTypeIndexKeepsAccessPrincipalsForTypeManagers(): void {
		$rows = $this->indexResponse(true);
		$this->assertSame(['alice'], $rows[0]['approver_users']);
		$this->assertSame(['leitende'], $rows[0]['approver_groups']);
		$this->assertSame(['bob'], $rows[0]['viewer_users']);
		$this->assertSame(['vorstand'], $rows[0]['viewer_groups']);
		$this->assertSame(['carol'], $rows[0]['editor_users']);
		$this->assertSame(['schulung'], $rows[0]['editor_groups']);
	}
	public function testCreateStoresSubmissionAndFormSettings(): void {
		$perm = $this->createMock(PermissionService::class);
		$perm->expects($this->once())->method('require')->with('training.types.write');
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->expects($this->once())->method('insert')->willReturnCallback(static function (TrainingType $type): TrainingType {
			$type->setId(9);
			return $type;
		});
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->method('normalizeUsers')->willReturn([]);
		$approval->method('normalizeGroups')->willReturn([]);

		$response = $this->controller($perm, $types, $approval)->create(
			name: 'Führungszeugnis',
			validity_months: 36,
			min_hours: 0.0,
			required: true,
			required_for_event: true,
			sort: -100,
			allow_own_submit: false,
			form_config: ['fields' => [
				'file' => 'hidden',
				'title' => 'required',
				'organisation' => 'optional',
				'hours' => 'hidden',
				'notes' => 'optional',
			]],
		);

		$this->assertSame(201, $response->getStatus());
		$this->assertFalse($response->getData()['allow_own_submit']);
		$this->assertSame('hidden', $response->getData()['form_config']['fields']['file']);
		$this->assertSame('required', $response->getData()['form_config']['fields']['title']);
		$this->assertSame('hidden', $response->getData()['form_config']['fields']['hours']);
	}

	public function testCreateRejectsInvalidFormConfiguration(): void {
		$perm = $this->createMock(PermissionService::class);
		$perm->method('require')->with('training.types.write');
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->expects($this->never())->method('insert');
		$approval = $this->createMock(TrainingApprovalService::class);

		$response = $this->controller($perm, $types, $approval)->create(
			name: 'Type',
			form_config: ['fields' => ['file' => 'sometimes']],
		);

		$this->assertSame(422, $response->getStatus());
	}


}
