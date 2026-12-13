<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests\Unit;

use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Db\TrainingRecord;
use OCA\LeiterrundeSchulungen\Db\TrainingRecordMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper;
use OCA\LeiterrundeSchulungen\Service\ModuleConfigService;
use OCA\LeiterrundeSchulungen\Service\TrainingApprovalService;
use OCA\LeiterrundeSchulungen\Service\TrainingRulesService;
use OCA\LeiterrundeSchulungen\Service\TrainingStatusService;
use PHPUnit\Framework\TestCase;

class TrainingStatusServiceTest extends TestCase {
	public function testStatusIncludesApprovedCurrentRecordsForOwner(): void {
		$type = $this->type(1, ['required' => true, 'minHours' => '8.00', 'validity' => 24, 'name' => 'Erste Hilfe']);
		$service = $this->service([$type], [
			$this->record(1, '2026-01-01', '8.00', 1),
			$this->record(2, '2020-01-01', '8.00', 1),
		], own: true);
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		$this->assertSame('ok', $status['types'][0]['state']);
		$this->assertSame('2026-01-01', $status['types'][0]['attended']);
		$this->assertCount(1, $status['types'][0]['records']);
		$this->assertSame('ok', $status['hours'][0]['state']);
		$this->assertSame(8.0, $status['hours'][0]['hours']);
	}

	public function testChildTypeCountsForParentAttendanceAndHours(): void {
		$parent = $this->type(1, ['required' => true, 'minHours' => '8.00', 'validity' => 24]);
		$child = $this->type(2, ['parentId' => 1]);
		$service = $this->service([$parent, $child], [
			$this->record(3, '2026-01-01', '9.00', 2),
		], own: true);
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		$this->assertSame('ok', $status['types'][0]['state']);
		$this->assertSame('ok', $status['hours'][0]['state']);
		$this->assertSame(9.0, $status['hours'][0]['hours']);
	}

	public function testUnrelatedTypeDoesNotFeedHourPool(): void {
		$parent = $this->type(1, ['required' => true, 'minHours' => '8.00', 'validity' => 24]);
		$other = $this->type(2);
		$service = $this->service([$parent, $other], [
			$this->record(4, '2026-01-01', '9.00', 2),
		], own: true);
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		$this->assertSame('missing', $status['types'][0]['state']);
		$this->assertSame('missing', $status['hours'][0]['state']);
		$this->assertSame(0.0, $status['hours'][0]['hours']);
	}

	public function testParentCycleInDataDoesNotHang(): void {
		$a = $this->type(1, ['parentId' => 2, 'minHours' => '8.00']);
		$b = $this->type(2, ['parentId' => 1]);
		$service = $this->service([$a, $b], [], own: true);
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		$this->assertCount(1, $status['hours']);
		$this->assertSame('missing', $status['hours'][0]['state']);
	}

	public function testFzTypeIsReportedThroughLegacyFzShapeWithRecordValidityOverride(): void {
		$fzType = $this->type(9, ['required' => true, 'requiredForEvent' => true, 'validity' => 36, 'isFz' => true]);
		$service = $this->service([$fzType], [
			$this->record(5, '2026-01-01', '0.00', 9, 72),
		], own: true);
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		$this->assertSame([], $status['types']);
		$this->assertSame('ok', $status['fz']['state']);
		$this->assertSame('2026-01-01', $status['fz']['issued']);
		$this->assertSame('2032-01-01', $status['fz']['expires']);
		$this->assertTrue($status['fz']['required']);
		$this->assertSame('ok', $status['overall']);
	}

	public function testFzRequirednessControlsOverallIndependentlyForPersonAndEvent(): void {
		$fzType = $this->type(9, ['required' => false, 'requiredForEvent' => false, 'validity' => 36, 'isFz' => true]);
		$service = $this->service([$fzType], [], own: true);
		$at = new \DateTimeImmutable('2026-06-01');
		$status = $service->personStatus($this->person(), $at);
		$check = $service->betreuerCheck($this->person(), $at, false);
		$this->assertSame('missing', $status['fz']['state']);
		$this->assertFalse($status['fz']['required']);
		$this->assertSame('ok', $status['overall']);
		$this->assertFalse($check['fz']['required_for_event']);
		$this->assertSame('ok', $check['overall']);
	}

	public function testDetailsAreRedactedWithoutOwnOrTypeViewAccess(): void {
		$type = $this->type(1, ['required' => true, 'validity' => 24]);
		$service = $this->service([$type], [
			$this->record(6, '2026-01-01', '2.00', 1),
		], own: false, canView: false);
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		$this->assertSame('ok', $status['types'][0]['state']);
		$this->assertNull($status['types'][0]['attended']);
		$this->assertNull($status['types'][0]['expires']);
		$this->assertSame([], $status['types'][0]['records']);
	}

	public function testTypeViewerSeesDetails(): void {
		$type = $this->type(1, ['required' => true, 'validity' => 24]);
		$service = $this->service([$type], [
			$this->record(7, '2026-01-01', '2.00', 1),
		], own: false, canView: true);
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		$this->assertSame('2026-01-01', $status['types'][0]['attended']);
		$this->assertCount(1, $status['types'][0]['records']);
	}

	/**
	 * @param TrainingType[] $types
	 * @param TrainingRecord[] $records
	 */
	private function service(array $types, array $records, bool $own, bool $canView = false): TrainingStatusService {
		$typeMapper = $this->createMock(TrainingTypeMapper::class);
		$typeMapper->method('findAll')->with(true)->willReturn($types);
		$recordMapper = $this->createMock(TrainingRecordMapper::class);
		$recordMapper->method('findApprovedForPerson')->with(7)->willReturn($records);
		$perm = $this->createMock(PermissionService::class);
		$perm->method('currentPerson')->willReturn($own ? $this->person() : null);
		$approval = $this->createMock(TrainingApprovalService::class);
		$approval->method('canViewType')->willReturn($canView);
		return new TrainingStatusService(new TrainingRulesService(), $typeMapper, $recordMapper,
			$this->createMock(PersonMapper::class), $this->config(), $perm, $approval);
	}

	private function config(): ModuleConfigService {
		$config = $this->createMock(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn (string $key): string => [
			'warn_days' => '60', 'hours_window_months' => '36', 'scope_statuses' => 'aktiv',
		][$key]);
		return $config;
	}

	private function person(): Person {
		return new class extends Person {
			public function __construct() {}
			public function getId(): int { return 7; }
		};
	}

	private function type(int $id, array $opts = []): TrainingType {
		return new class($id, $opts) extends TrainingType {
			public function __construct(private int $typeId, private array $options) {}
			public function getId(): int { return $this->typeId; }
			public function getName(): string { return $this->options['name'] ?? 'Type ' . $this->typeId; }
			public function getRequired(): bool { return $this->options['required'] ?? false; }
			public function getRequiredForEvent(): bool { return $this->options['requiredForEvent'] ?? false; }
			public function getMinHours(): string { return $this->options['minHours'] ?? '0.00'; }
			public function getValidityMonths(): int { return $this->options['validity'] ?? 0; }
			public function getParentId(): ?int { return $this->options['parentId'] ?? null; }
			public function getIsFz(): bool { return $this->options['isFz'] ?? false; }
		};
	}

	private function record(int $id, string $date, string $hours, int $typeId = 1, ?int $validityMonths = null): TrainingRecord {
		return new class($id, $date, $hours, $typeId, $validityMonths) extends TrainingRecord {
			public function __construct(private int $recordId, private string $date, private string $recordHours, private int $recordTypeId, private ?int $recordValidity) {}
			public function getId(): int { return $this->recordId; }
			public function getTypeId(): int { return $this->recordTypeId; }
			public function getTitle(): string { return 'Training'; }
			public function getAttendedDate(): string { return $this->date; }
			public function getHours(): string { return $this->recordHours; }
			public function getValidityMonths(): ?int { return $this->recordValidity; }
		};
	}
}
