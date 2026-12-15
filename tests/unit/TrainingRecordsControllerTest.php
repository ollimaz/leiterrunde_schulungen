<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests\Unit;

use OCA\Leiterrunde\Db\Person;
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
use OCP\Files\File;
use OCP\IRequest;
use OCP\IUser;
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

	private function record(int $id, int $personId, int $typeId, string $status = 'pending', string $createdBy = 'submitter'): TrainingRecord {
		$record = new TrainingRecord();
		$record->setId($id);
		$record->setPersonId($personId);
		$record->setTypeId($typeId);
		$record->setAttendedDate('2026-01-15');
		$record->setHours('2');
		$record->setStatus($status);
		$record->setCreatedBy($createdBy);
		$record->setCreatedAt(1234500000);
		return $record;
	}

	private function typeWithId(int $id): TrainingType {
		$type = new TrainingType();
		$type->setId($id);
		$type->setName('Type ' . $id);
		return $type;
	}

	private function configureForm(TrainingType $type, array $fields): TrainingType {
		$type->setFormConfig(json_encode(['fields' => $fields], JSON_THROW_ON_ERROR));
		return $type;
	}

	private function person(int $id): Person {
		return new class($id) extends Person {
			public function __construct(private int $personId) {}
			public function getId(): int { return $this->personId; }
			public function getFirstName(): string { return 'Ada'; }
			public function getLastName(): string { return 'Example'; }
		};
	}

	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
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

	public function testIndexContainsOwnAndTypeVisibleRecordsOnly(): void {
		$ownRecord = $this->record(1, 34, 7);
		$visible = $this->record(2, 99, 8);
		$hidden = $this->record(3, 99, 9);
			$types = [$this->typeWithId(7), $this->typeWithId(8), $this->typeWithId(9)];

		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('findFiltered')->willReturn([$ownRecord, $visible, $hidden]);
		$typeMapper = $this->createMock(TrainingTypeMapper::class);
		$typeMapper->method('findAll')->willReturn($types);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($this->person(34));
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->method('canViewType')->willReturnCallback(static fn (TrainingType $type): bool => $type->getId() === 8);

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $typeMapper,
			PermissionService::class => $perm,
			TrainingApprovalService::class => $approval,
		])->index();

		$this->assertSame([1, 2], array_column($response->getData(), 'id'));
	}

	public function testCreateForAnotherPersonRequiresTypeEditorNotLegacySubmitCapability(): void {
		$type = $this->typeWithId(7);
		$type->setAllowOwnSubmit(false);
		$typeMapper = $this->createMock(TrainingTypeMapper::class);
		$typeMapper->method('find')->with(7)->willReturn($type);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($this->person(34));
		$perm->method('requireLoggedIn')->willReturn($this->user('editor'));
		$perm->expects($this->never())->method('require');
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->expects($this->once())->method('requireEditForType')->with($type);
		$approval->method('canEditType')->willReturn(true);
			$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('insert')->willReturnCallback(static function (TrainingRecord $record): TrainingRecord {
			$record->setId(55);
			return $record;
		});
		$persons = $this->createMock(PersonMapper::class);
		$persons->method('find')->with(99)->willReturn($this->person(99));

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $typeMapper,
			PermissionService::class => $perm,
			TrainingApprovalService::class => $approval,
			PersonMapper::class => $persons,
		])->create(99, 7, '2026-01-15', 2.0);

		$this->assertSame(201, $response->getStatus());
		$this->assertSame(99, $response->getData()['person_id']);
	}

	public function testDecidedRecordMutationUsesEditorAcl(): void {
		$record = $this->record(12, 99, 7, 'approved');
		$type = $this->typeWithId(7);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->with(12)->willReturn($record);
		$records->expects($this->once())->method('update')->willReturnArgument(0);
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->with(7)->willReturn($type);
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->expects($this->once())->method('requireEditForType')->with($type);
		$approval->expects($this->never())->method('requireForType');
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);

		$response = $this->controller([
			IRequest::class => $request,
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			TrainingApprovalService::class => $approval,
		])->update(12, null, '2026-02-01');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('2026-02-01', $response->getData()['attended_date']);
	}

	public function testApproverWithoutEditorAclCannotMutateDecidedRecord(): void {
		$record = $this->record(12, 99, 7, 'approved');
		$type = $this->typeWithId(7);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->willReturn($record);
		$records->expects($this->never())->method('update');
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->willReturn($type);
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->method('requireEditForType')->willThrowException(new ForbiddenException('No permission for this training type'));

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			TrainingApprovalService::class => $approval,
		])->update(12, null, '2026-02-01');

		$this->assertSame(403, $response->getStatus());
		$this->assertSame('2026-01-15', $record->getAttendedDate());
	}

	public function testOwnPendingRecordCanStillBeCorrectedWithoutEditorAcl(): void {
		$record = $this->record(12, 34, 7, 'pending', 'owner');
		$type = $this->typeWithId(7);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->willReturn($record);
		$records->expects($this->once())->method('update')->willReturnArgument(0);
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->willReturn($type);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($this->person(34));
		$perm->method('requireLoggedIn')->willReturn($this->user('owner'));
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->expects($this->never())->method('requireEditForType');
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);

		$response = $this->controller([
			IRequest::class => $request,
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			PermissionService::class => $perm,
			TrainingApprovalService::class => $approval,
		])->update(12, null, '2026-02-01');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('2026-02-01', $response->getData()['attended_date']);
	}

	public function testDestroyRemovesStoredFileWhenDeletingRecord(): void {
		$record = $this->record(12, 99, 7, 'approved');
		$record->setFileOwner('owner');
		$record->setFileId(123);
		$type = $this->typeWithId(7);

		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('delete');
		$files = $this->createMock(DocumentStorageService::class);
		$files->expects($this->once())->method('get')->with('owner', 123)->willReturn($file);

		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->with(12)->willReturn($record);
		$records->expects($this->once())->method('delete')->with($record);
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->with(7)->willReturn($type);
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->expects($this->once())->method('requireEditForType')->with($type);
		$audit = $this->createMock(AuditService::class);
		$audit->expects($this->once())->method('diff')
			->with(
				'training_record',
				12,
				$this->callback(static fn (array $before): bool => $before['file_id'] === 123 && $before['status'] === 'approved'),
				['_action' => 'deleted'],
			);

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			DocumentStorageService::class => $files,
			TrainingApprovalService::class => $approval,
			AuditService::class => $audit,
		])->destroy(12);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['ok' => true], $response->getData());
	}

	public function testOwnSubmissionCanBeDisabledPerType(): void {
		$type = $this->typeWithId(7);
		$type->setAllowOwnSubmit(false);
		$typeMapper = $this->createMock(TrainingTypeMapper::class);
		$typeMapper->method('find')->with(7)->willReturn($type);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($this->person(34));
		$perm->expects($this->once())->method('require')->with('training.records.submitOwn');
		$perm->expects($this->never())->method('requireLoggedIn');
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->expects($this->never())->method('insert');

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $typeMapper,
			PermissionService::class => $perm,
		])->create(34, 7, '2026-01-15', 0.0);

		$this->assertSame(403, $response->getStatus());
	}

	public function testOwnSubmissionWithoutFileSucceedsBecauseFilesAreRequiredBeforeApproval(): void {
		$type = $this->typeWithId(7);
		$typeMapper = $this->createMock(TrainingTypeMapper::class);
		$typeMapper->method('find')->with(7)->willReturn($type);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($this->person(34));
		$perm->method('require')->with('training.records.submitOwn');
		$perm->method('requireLoggedIn')->willReturn($this->user('owner'));
		$persons = $this->createMock(PersonMapper::class);
		$persons->method('find')->with(34)->willReturn($this->person(34));
		$request = $this->createMock(IRequest::class);
		$request->method('getUploadedFile')->with('file')->willReturn(null);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->expects($this->once())->method('insert')->willReturnCallback(static function (TrainingRecord $record): TrainingRecord {
			$record->setId(55);
			return $record;
		});
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->method('approverRecipients')->with($type)->willReturn(['users' => [], 'groups' => []]);

		$response = $this->controller([
			IRequest::class => $request,
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $typeMapper,
			PermissionService::class => $perm,
			PersonMapper::class => $persons,
			TrainingApprovalService::class => $approval,
		])->create(34, 7, '2026-01-15', 0.0);

		$this->assertSame(201, $response->getStatus());
		$this->assertNull($response->getData()['file_id']);
	}

	public function testCreateRejectsMissingRequiredNonFileFields(): void {
		$type = $this->configureForm($this->typeWithId(7), ['title' => 'required', 'hours' => 'required']);
		$typeMapper = $this->createMock(TrainingTypeMapper::class);
		$typeMapper->method('find')->with(7)->willReturn($type);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($this->person(34));
		$perm->method('require')->with('training.records.submitOwn');
		$perm->method('requireLoggedIn')->willReturn($this->user('owner'));
		$persons = $this->createMock(PersonMapper::class);
		$persons->method('find')->with(34)->willReturn($this->person(34));
		$request = $this->createMock(IRequest::class);
		$request->method('getUploadedFile')->with('file')->willReturn(null);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->expects($this->never())->method('insert');

		$response = $this->controller([
			IRequest::class => $request,
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $typeMapper,
			PermissionService::class => $perm,
			PersonMapper::class => $persons,
		])->create(34, 7, '2026-01-15', 0.0);

		$this->assertSame(422, $response->getStatus());
	}

	public function testOwnPendingRecordCannotBeRetargetedToTypeWithSelfServiceDisabled(): void {
		$record = $this->record(12, 34, 7, 'pending', 'owner');
		$sourceType = $this->typeWithId(7);
		$targetType = $this->typeWithId(8);
		$targetType->setAllowOwnSubmit(false);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->with(12)->willReturn($record);
		$records->expects($this->never())->method('update');
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->willReturnCallback(static fn (int $id): TrainingType => $id === 7 ? $sourceType : $targetType);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($this->person(34));
		$perm->method('requireLoggedIn')->willReturn($this->user('owner'));
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);

		$response = $this->controller([
			IRequest::class => $request,
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			PermissionService::class => $perm,
		])->update(12, 8);

		$this->assertSame(403, $response->getStatus());
		$this->assertSame(7, $record->getTypeId());
	}

	public function testUpdateRejectsMissingRequiredFieldsOnTargetType(): void {
		$record = $this->record(12, 34, 7, 'pending', 'owner');
		$sourceType = $this->typeWithId(7);
		$targetType = $this->configureForm($this->typeWithId(8), ['title' => 'required']);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->with(12)->willReturn($record);
		$records->expects($this->never())->method('update');
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->willReturnCallback(static fn (int $id): TrainingType => $id === 7 ? $sourceType : $targetType);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($this->person(34));
		$perm->method('requireLoggedIn')->willReturn($this->user('owner'));
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);

		$response = $this->controller([
			IRequest::class => $request,
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			PermissionService::class => $perm,
		])->update(12, 8);

		$this->assertSame(422, $response->getStatus());
	}

	public function testApprovalRequiresConfiguredFile(): void {
		$record = $this->record(12, 99, 7);
		$type = $this->typeWithId(7);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->with(12)->willReturn($record);
		$records->expects($this->never())->method('update');
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->with(7)->willReturn($type);
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->expects($this->once())->method('requireForType')->with($type);
		$files = $this->createMock(DocumentStorageService::class);
		$files->expects($this->never())->method('get');

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			TrainingApprovalService::class => $approval,
			DocumentStorageService::class => $files,
		])->approve(12);

		$this->assertSame(422, $response->getStatus());
	}

	public function testApprovalRequiresConfiguredNonFileFields(): void {
		$record = $this->record(12, 99, 7);
		$type = $this->configureForm($this->typeWithId(7), ['title' => 'required', 'file' => 'optional']);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->with(12)->willReturn($record);
		$records->expects($this->never())->method('update');
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->with(7)->willReturn($type);
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->expects($this->once())->method('requireForType')->with($type);

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			TrainingApprovalService::class => $approval,
		])->approve(12);

		$this->assertSame(422, $response->getStatus());
	}

	public function testApprovalSucceedsWhenRequiredFileExists(): void {
		$record = $this->record(12, 99, 7);
		$record->setFileOwner('owner');
		$record->setFileId(123);
		$type = $this->typeWithId(7);
		$file = $this->createMock(File::class);
		$files = $this->createMock(DocumentStorageService::class);
		$files->expects($this->once())->method('get')->with('owner', 123)->willReturn($file);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->with(12)->willReturn($record);
		$records->expects($this->once())->method('update')->willReturnArgument(0);
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('find')->with(7)->willReturn($type);
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->expects($this->once())->method('requireForType')->with($type);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('requireLoggedIn')->willReturn($this->user('approver'));

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			TrainingTypeMapper::class => $types,
			TrainingApprovalService::class => $approval,
			DocumentStorageService::class => $files,
			PermissionService::class => $perm,
		])->approve(12);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('approved', $response->getData()['status']);
	}

	public function testOwnerCanRemoveRequiredFileBeforeApproval(): void {
		$record = $this->record(12, 34, 7, 'pending', 'owner');
		$record->setFileOwner('owner');
		$record->setFileId(123);
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('delete');
		$files = $this->createMock(DocumentStorageService::class);
		$files->expects($this->once())->method('get')->with('owner', 123)->willReturn($file);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('find')->with(12)->willReturn($record);
		$records->expects($this->once())->method('update')->willReturnArgument(0);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($this->person(34));
		$perm->method('requireLoggedIn')->willReturn($this->user('owner'));

		$response = $this->controller([
			TrainingRecordMapper::class => $records,
			PermissionService::class => $perm,
			DocumentStorageService::class => $files,
		])->deleteFile(12);

		$this->assertSame(200, $response->getStatus());
		$this->assertNull($response->getData()['file_id']);
	}

}
