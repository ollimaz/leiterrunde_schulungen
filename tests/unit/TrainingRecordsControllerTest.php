<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests\Unit;

use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ForbiddenException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\DocumentStorageService;
use OCA\Leiterrunde\Service\NotificationService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeSchulungen\Controller\Api\TrainingRecordsController;
use OCA\LeiterrundeSchulungen\Db\TrainingOrganisationMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingRecord;
use OCA\LeiterrundeSchulungen\Db\TrainingRecordMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper;
use OCA\LeiterrundeSchulungen\Service\TrainingApprovalService;
use OCA\LeiterrundeSchulungen\Service\TrainingSessionService;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TrainingRecordsControllerTest extends TestCase {
	private function decidedRecord(string $status): TrainingRecord {
		$record = new TrainingRecord();
		$record->setId(12);
		$record->setPersonId(34);
		$record->setTypeId(7);
		$record->setAttendedDate('2026-01-15');
		$record->setHours('2');
		$record->setStatus($status);
		$record->setDecidedBy('boss');
		$record->setDecidedAt(1234567890);
		$record->setDecisionNote('checked');
		$record->setCreatedBy('submitter');
		$record->setCreatedAt(1234500000);
		return $record;
	}

	private function type(): TrainingType {
		$type = new TrainingType();
		$type->setName('Kinderschutz');
		return $type;
	}

	/** @param array<string, object> $mocks */
	private function controller(array $mocks): TrainingRecordsController {
		$make = function (string $class) use ($mocks): object {
			return $mocks[$class] ?? $this->createMock($class);
		};
		return new TrainingRecordsController(
			$make(IRequest::class),
			$make(LoggerInterface::class),
			$make(PermissionService::class),
			$make(TrainingRecordMapper::class),
			$make(TrainingTypeMapper::class),
			$make(DocumentStorageService::class),
			$make(AuditService::class),
			$make(NotificationService::class),
			$make(SettingsService::class),
			$make(PersonMapper::class),
			$make(TrainingSessionService::class),
			$make(TrainingApprovalService::class),
			$make(TrainingOrganisationMapper::class),
		);
	}

	public function testReopenClearsDecisionAfterTypeApprovalCheck(): void {
		$record = $this->decidedRecord('approved');
		$type = $this->type();
		$before = null;

		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->with(12)->willReturn($record);
		$records->expects($this->once())->method('update')
			->with($this->callback(static function (TrainingRecord $updated): bool {
				return $updated->getStatus() === 'pending'
					&& $updated->getDecidedBy() === null
					&& $updated->getDecidedAt() === null
					&& $updated->getDecisionNote() === null;
			}))
			->willReturnArgument(0);

		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->with(7)->willReturn($type);

		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->expects($this->once())->method('requireForType')->with($type);

		$audit = $this->createMock(AuditService::class);
		$audit->expects($this->once())->method('diff')
			->with(
				'training_record',
				12,
				$this->callback(static function (array $old) use (&$before): bool {
					$before = $old;
					return $old['status'] === 'approved' && $old['decided_by'] === 'boss';
				}),
				$this->callback(static fn (array $new): bool => $new['status'] === 'pending' && $new['decided_by'] === null),
			);

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			TrainingApprovalService::class => $approval,
			AuditService::class => $audit,
		])->reopen(12);

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('pending', $data['status']);
		$this->assertNull($data['decided_by']);
		$this->assertNull($data['decided_at']);
		$this->assertNull($data['decision_note']);
		$this->assertSame('approved', $before['status']);
	}

	public function testReopenDoesNotUpdateWhenTypeApprovalIsDenied(): void {
		$record = $this->decidedRecord('approved');
		$type = $this->type();

		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->willReturn($record);
		$records->expects($this->never())->method('update');

		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->willReturn($type);

		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->method('requireForType')->willThrowException(new ForbiddenException('No permission for this training type'));

		$audit = $this->createMock(AuditService::class);
		$audit->expects($this->never())->method('diff');

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			TrainingApprovalService::class => $approval,
			AuditService::class => $audit,
		])->reopen(12);

		$this->assertSame(403, $response->getStatus());
		$this->assertSame('approved', $record->getStatus());
	}

	public function testReopenRejectsPendingRecordsWithoutChangingThem(): void {
		$record = $this->decidedRecord('pending');
		$type = $this->type();

		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->willReturn($record);
		$records->expects($this->never())->method('update');

		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->willReturn($type);

		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->expects($this->once())->method('requireForType')->with($type);

		$audit = $this->createMock(AuditService::class);
		$audit->expects($this->never())->method('diff');

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			TrainingApprovalService::class => $approval,
			AuditService::class => $audit,
		])->reopen(12);

		$this->assertSame(409, $response->getStatus());
		$this->assertSame('pending', $record->getStatus());
	}
}
