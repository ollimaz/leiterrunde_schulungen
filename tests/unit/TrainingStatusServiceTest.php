<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests\Unit;

use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\LeiterrundeSchulungen\Db\FzRecordMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingRecord;
use OCA\LeiterrundeSchulungen\Db\TrainingRecordMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper;
use OCA\LeiterrundeSchulungen\Service\ModuleConfigService;
use OCA\LeiterrundeSchulungen\Service\TrainingRulesService;
use OCA\LeiterrundeSchulungen\Service\TrainingStatusService;
use PHPUnit\Framework\TestCase;

class TrainingStatusServiceTest extends TestCase {
	public function testStatusIncludesOnlyApprovedCurrentContributingRecords(): void {
		$person = new class extends Person {
			public function __construct() {}
			public function getId(): int { return 7; }
		};
		$type = new class extends TrainingType {
			public function __construct() {}
			public function getId(): int { return 1; }
			public function getName(): string { return 'Erste Hilfe'; }
			public function getRequired(): bool { return true; }
			public function getMinHours(): string { return '8.00'; }
			public function getValidityMonths(): int { return 24; }
		};
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('findAll')->with(true)->willReturn([$type]);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('findApprovedForPerson')->with(7)->willReturn([
			$this->record(1, '2026-01-01', '8.00'),
			$this->record(2, '2020-01-01', '20.00'),
			$this->record(3, '2027-01-01', '8.00'),
		]);
		$config = $this->createMock(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn (string $key): string => [
			'warn_days' => '60', 'hours_window_months' => '36',
			'fz_required' => '1', 'fz_required_for_event' => '1',
		][$key]);
		$service = new TrainingStatusService(new TrainingRulesService(), $types, $records,
			$this->fzMapperOk(), $this->createMock(PersonMapper::class), $config);
		$status = $service->personStatus($person, new \DateTimeImmutable('2026-06-01'));
		$this->assertSame('ok', $status['overall']);
		$this->assertCount(1, $status['types'][0]['records']);
		$this->assertSame('2028-01-01', $status['types'][0]['records'][0]['expires']);
		$this->assertCount(1, $status['hours']);
		$this->assertSame('Erste Hilfe', $status['hours'][0]['name']);
		$this->assertSame('ok', $status['hours'][0]['state']);
		$this->assertSame(8.0, $status['hours'][0]['required']);
		$this->assertSame([
			'id' => 1, 'type_id' => 1, 'title' => 'First aid',
			'attended_date' => '2026-01-01', 'hours' => 8.0,
			'expires' => '2029-01-01', 'valid_until' => '2028-12-31',
		], $status['hours'][0]['records'][0]);
		$this->assertSame('2028-12-31', $status['hours'][0]['valid_until']);
	}

	public function testChildTypeCountsForParentAttendanceAndHours(): void {
		$parent = new class extends TrainingType {
			public function __construct() {}
			public function getId(): int { return 1; }
			public function getName(): string { return 'Erste Hilfe'; }
			public function getRequired(): bool { return true; }
			public function getMinHours(): string { return '8.00'; }
			public function getValidityMonths(): int { return 24; }
		};
		$child = new class extends TrainingType {
			public function __construct() {}
			public function getId(): int { return 2; }
			public function getName(): string { return 'Erweiterte Erste Hilfe'; }
			public function getParentId(): ?int { return 1; }
		};
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('findAll')->with(true)->willReturn([$parent, $child]);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('findApprovedForPerson')->with(7)->willReturn([
			$this->record(5, '2026-01-01', '9.00', 2),
		]);
		$service = new TrainingStatusService(new TrainingRulesService(), $types, $records,
			$this->fzMapperOk(), $this->createMock(PersonMapper::class),
			$this->config());
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		// Ein Nachweis der Kind-Art erfüllt Besuch und Mindeststunden der Eltern-Art.
		$this->assertSame('ok', $status['types'][0]['state']);
		$this->assertSame('ok', $status['hours'][0]['state']);
		$this->assertSame(9.0, $status['hours'][0]['hours']);
		$this->assertSame('ok', $status['overall']);
	}

	public function testUnrelatedTypeDoesNotFeedHourPool(): void {
		$parent = new class extends TrainingType {
			public function __construct() {}
			public function getId(): int { return 1; }
			public function getName(): string { return 'Erste Hilfe'; }
			public function getRequired(): bool { return true; }
			public function getMinHours(): string { return '8.00'; }
			public function getValidityMonths(): int { return 24; }
		};
		$other = new class extends TrainingType {
			public function __construct() {}
			public function getId(): int { return 2; }
		};
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('findAll')->with(true)->willReturn([$parent, $other]);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('findApprovedForPerson')->with(7)->willReturn([
			$this->record(5, '2026-01-01', '9.00', 2),
		]);
		$service = new TrainingStatusService(new TrainingRulesService(), $types, $records,
			$this->createMock(FzRecordMapper::class), $this->createMock(PersonMapper::class),
			$this->config());
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		// Ohne parent_id-Beziehung zählt der fremde Nachweis weder Besuch noch Stunden.
		$this->assertSame('missing', $status['types'][0]['state']);
		$this->assertSame('missing', $status['hours'][0]['state']);
		$this->assertSame(0.0, $status['hours'][0]['hours']);
	}

	public function testParentCycleInDataDoesNotHang(): void {
		$a = new class extends TrainingType {
			public function __construct() {}
			public function getId(): int { return 1; }
			public function getParentId(): ?int { return 2; }
			public function getMinHours(): string { return '8.00'; }
		};
		$b = new class extends TrainingType {
			public function __construct() {}
			public function getId(): int { return 2; }
			public function getParentId(): ?int { return 1; }
		};
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('findAll')->with(true)->willReturn([$a, $b]);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('findApprovedForPerson')->with(7)->willReturn([]);
		$service = new TrainingStatusService(new TrainingRulesService(), $types, $records,
			$this->createMock(FzRecordMapper::class), $this->createMock(PersonMapper::class),
			$this->config());
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		$this->assertCount(1, $status['hours']);
		$this->assertSame('missing', $status['hours'][0]['state']);
	}

	public function testFzForViewerShowsOwnExpiryWithoutFzPermission(): void {
		$service = $this->serviceWithFz();
		$person = $this->person();
		$at = new \DateTimeImmutable('2026-06-01');
		$this->assertSame(['state' => 'ok', 'issued' => '2026-01-01', 'expires' => '2032-01-01', 'required' => true],
			$service->fzForViewer($person, $at, true, false, false));
		$this->assertSame(['state' => 'ok', 'issued' => '2026-01-01', 'expires' => '2032-01-01', 'required' => true],
			$service->fzForViewer($person, $at, false, true, false));
		$this->assertSame(['state' => 'ok', 'expires' => '2032-01-01', 'required' => true],
			$service->fzForViewer($person, $at, false, false, true));
		$this->assertSame(['state' => 'ok', 'required' => true],
			$service->fzForViewer($person, $at, false, false, false));
	}

	public function testOptionalFzDoesNotAffectOverallPersonStatus(): void {
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('findAll')->with(true)->willReturn([]);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('findApprovedForPerson')->with(7)->willReturn([]);
		$fz = $this->createMock(FzRecordMapper::class);
		$fz->method('findLatestForPerson')->willReturn(null);
		$config = $this->createMock(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn (string $key): string => [
			'warn_days' => '60', 'hours_window_months' => '36',
			'fz_required' => '0', 'fz_required_for_event' => '1',
		][$key]);
		$service = new TrainingStatusService(new TrainingRulesService(), $types, $records,
			$fz, $this->createMock(PersonMapper::class), $config);
		$status = $service->personStatus($this->person(), new \DateTimeImmutable('2026-06-01'));
		$this->assertSame('missing', $status['fz']['state']);
		$this->assertFalse($status['fz']['required']);
		$this->assertSame('ok', $status['overall']);
	}

	public function testFzNotRequiredForEventsDoesNotAffectBetreuerOverall(): void {
		$types = $this->createMock(TrainingTypeMapper::class);
		$types->method('findAll')->with(true)->willReturn([]);
		$records = $this->createMock(TrainingRecordMapper::class);
		$records->method('findApprovedForPerson')->with(7)->willReturn([]);
		$fz = $this->createMock(FzRecordMapper::class);
		$fz->method('findLatestForPerson')->willReturn(null);
		$config = $this->createMock(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn (string $key): string => [
			'warn_days' => '60', 'hours_window_months' => '36',
			'fz_required' => '1', 'fz_required_for_event' => '0',
		][$key]);
		$service = new TrainingStatusService(new TrainingRulesService(), $types, $records,
			$fz, $this->createMock(PersonMapper::class), $config);
		$check = $service->betreuerCheck($this->person(), new \DateTimeImmutable('2026-06-01'), false);
		$this->assertSame('missing', $check['fz']['state']);
		$this->assertFalse($check['fz']['required_for_event']);
		$this->assertSame('ok', $check['overall']);
	}

	private function serviceWithFz(): TrainingStatusService {
		$fz = new class extends \OCA\LeiterrundeSchulungen\Db\FzRecord {
			public function __construct() {}
			public function getIssuedAt(): string { return '2026-01-01'; }
			public function getValidMonths(): int { return 72; }
		};
		$fzMapper = $this->createMock(FzRecordMapper::class);
		$fzMapper->method('findLatestForPerson')->with(7)->willReturn($fz);
		return new TrainingStatusService(new TrainingRulesService(),
			$this->createMock(TrainingTypeMapper::class), $this->createMock(TrainingRecordMapper::class),
			$fzMapper, $this->createMock(PersonMapper::class), $this->config());
	}

	private function fzMapperOk(): FzRecordMapper {
		$fz = new class extends \OCA\LeiterrundeSchulungen\Db\FzRecord {
			public function __construct() {}
			public function getIssuedAt(): string { return '2026-01-01'; }
			public function getValidMonths(): int { return 72; }
		};
		$fzMapper = $this->createMock(FzRecordMapper::class);
		$fzMapper->method('findLatestForPerson')->willReturn($fz);
		return $fzMapper;
	}

	private function config(): ModuleConfigService {
		$config = $this->createMock(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn (string $key): string => [
			'warn_days' => '60', 'hours_window_months' => '36',
			'fz_required' => '1', 'fz_required_for_event' => '1',
		][$key]);
		return $config;
	}

	private function person(): Person {
		return new class extends Person {
			public function __construct() {}
			public function getId(): int { return 7; }
		};
	}

	private function record(int $id, string $date, string $hours, int $typeId = 1): TrainingRecord {
		return new class($id, $date, $hours, $typeId) extends TrainingRecord {
			public function __construct(private int $recordId, private string $date, private string $recordHours, private int $recordTypeId) {}
			public function getId(): int { return $this->recordId; }
			public function getTypeId(): int { return $this->recordTypeId; }
			public function getTitle(): string { return 'First aid'; }
			public function getAttendedDate(): string { return $this->date; }
			public function getHours(): string { return $this->recordHours; }
		};
	}
}
