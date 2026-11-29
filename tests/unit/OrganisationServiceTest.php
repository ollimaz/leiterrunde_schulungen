<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Exception\ForbiddenException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeSchulungen\Db\TrainingOrganisation;
use OCA\LeiterrundeSchulungen\Db\TrainingOrganisationMapper;
use OCA\LeiterrundeSchulungen\Service\OrganisationService;
use OCP\IDBConnection;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

if (!class_exists(\OCP\DB\Exception::class)) {
	eval('namespace OCP\DB; class Exception extends \Exception {
		public const REASON_UNIQUE_CONSTRAINT_VIOLATION = 14;
		public function __construct(private ?int $reason = null, string $message = "") { parent::__construct($message); }
		public function getReason(): ?int { return $this->reason; }
	}');
}

class OrganisationServiceTest extends TestCase {
	private PermissionService $perm;
	private TrainingOrganisationMapper $orgs;
	private IDBConnection $db;
	private AuditService $audit;
	private OrganisationService $service;

	protected function setUp(): void {
		$this->perm = $this->createMock(PermissionService::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('trainer');
		$this->perm->method('requireLoggedIn')->willReturn($user);
		$this->orgs = $this->createMock(TrainingOrganisationMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->audit = $this->createMock(AuditService::class);
		$this->service = new OrganisationService($this->perm, $this->orgs, $this->db, $this->audit);
	}

	private function org(int $id, string $name): TrainingOrganisation {
		return new class($id, $name) extends TrainingOrganisation {
			public function __construct(private int $oid, private string $oname) {}
			public function getId(): int { return $this->oid; }
			public function getName(): string { return $this->oname; }
			public function jsonSerialize(): array { return ['id' => $this->oid, 'name' => $this->oname]; }
		};
	}

	public function testRankPrefersExactThenPrefixThenSubstring(): void {
		$ranked = OrganisationService::rank('dpsg', [
			$this->org(1, 'Stamm DPSG Nord'),
			$this->org(2, 'DPSG'),
			$this->org(3, 'DPSG Stamm'),
			$this->org(4, 'Andere'),
		]);
		$this->assertSame([2, 3, 1], array_map(fn ($o) => $o->getId(), $ranked));
	}

	public function testRankToleratesTypos(): void {
		$ranked = OrganisationService::rank('DPSV', [
			$this->org(1, 'DPSG'),
			$this->org(2, 'Caritas'),
		]);
		$this->assertSame([1], array_map(fn ($o) => $o->getId(), $ranked));
	}

	public function testRankMatchesTypoInCompoundWord(): void {
		$ranked = OrganisationService::rank('Beteuerkurs', [
			$this->org(1, 'Betreuerkurs Bayern'),
			$this->org(2, 'Sonstiges'),
		]);
		$this->assertSame([1], array_map(fn ($o) => $o->getId(), $ranked));
	}

	public function testRankMatchesReorderedWordsWithTypos(): void {
		$ranked = OrganisationService::rank('stamm dpsgg', [
			$this->org(1, 'DPSG Stamm'),
			$this->org(2, 'BRK Kreisverband'),
		]);
		$this->assertSame([1], array_map(fn ($o) => $o->getId(), $ranked));
	}

	public function testRankDropsUnrelatedNames(): void {
		$this->assertSame([], OrganisationService::rank('Rotes Kreuz', [
			$this->org(1, 'DPSG Stamm'),
		]));
	}

	public function testSearchRequiresAppAccess(): void {
		$this->perm->expects($this->once())->method('require')->with('app.access')
			->willThrowException(new ForbiddenException('No permission'));
		$this->orgs->expects($this->never())->method('findAll');
		$this->expectException(ForbiddenException::class);
		$this->service->search('x');
	}

	public function testSearchWithoutQueryReturnsAll(): void {
		$this->orgs->method('findAll')->willReturn([$this->org(1, 'A'), $this->org(2, 'B')]);
		$this->assertSame(['A', 'B'], array_column($this->service->search(null), 'name'));
	}

	public function testSearchLimitsSuggestions(): void {
		$many = [];
		for ($i = 1; $i <= 40; $i++) {
			$many[] = $this->org($i, 'Kurs ' . $i);
		}
		$this->orgs->method('findAll')->willReturn($many);
		$this->assertCount(OrganisationService::MAX_SUGGESTIONS, $this->service->search('kurs'));
	}

	public function testCreateRequiresSubmitPermission(): void {
		$this->perm->method('has')->willReturn(false);
		$this->perm->expects($this->once())->method('require')->with('training.records.submitOther')
			->willThrowException(new ForbiddenException('No permission'));
		$this->orgs->expects($this->never())->method('create');
		$this->expectException(ForbiddenException::class);
		$this->service->createOrGet('DPSG');
	}

	public function testCreateReturnsExistingOnSameNameDifferentCase(): void {
		$this->perm->method('has')->willReturn(true);
		$existing = $this->org(5, 'DPSG Stamm');
		$this->orgs->expects($this->once())->method('findByNameLc')->with('dpsg stamm')->willReturn($existing);
		$this->orgs->expects($this->never())->method('create');
		$result = $this->service->createOrGet(' dpsg  stamm ');
		$this->assertFalse($result['created']);
		$this->assertSame(5, $result['org']->getId());
	}

	public function testCreateInsertsAndAuditsNewOrganisation(): void {
		$this->perm->method('has')->willReturn(true);
		$this->orgs->method('findByNameLc')->willReturn(null);
		$this->orgs->expects($this->once())->method('create')->with('DPSG', 'dpsg', 'trainer')
			->willReturn($this->org(7, 'DPSG'));
		$this->audit->expects($this->once())->method('diff')->with('training_organisation', 7);
		$result = $this->service->createOrGet('DPSG');
		$this->assertTrue($result['created']);
		$this->assertSame(7, $result['org']->getId());
	}

	public function testCreateResolvesUniqueConstraintRace(): void {
		$this->perm->method('has')->willReturn(true);
		$existing = $this->org(9, 'DPSG');
		$this->orgs->method('findByNameLc')->willReturnOnConsecutiveCalls(null, $existing);
		$this->orgs->method('create')->willThrowException(
			new \OCP\DB\Exception(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION));
		$result = $this->service->createOrGet('DPSG');
		$this->assertFalse($result['created']);
		$this->assertSame(9, $result['org']->getId());
	}

	public function testCreateRejectsEmptyName(): void {
		$this->perm->method('has')->willReturn(true);
		$this->expectException(ApiException::class);
		$this->service->createOrGet('   ');
	}

	public function testCreateRejectsTooLongName(): void {
		$this->perm->method('has')->willReturn(true);
		$this->expectException(ApiException::class);
		$this->service->createOrGet(str_repeat('x', 201));
	}

	public function testRenameRequiresWritePermission(): void {
		$this->perm->expects($this->once())->method('require')->with('training.types.write')
			->willThrowException(new ForbiddenException('No permission'));
		$this->orgs->expects($this->never())->method('find');
		$this->expectException(ForbiddenException::class);
		$this->service->rename(1, 'Neu');
	}

	public function testRenameRejectsNameClash(): void {
		$this->orgs->method('find')->willReturn($this->org(1, 'Alt'));
		$this->orgs->method('findByNameLc')->willReturn($this->org(2, 'Belegt'));
		$this->orgs->expects($this->never())->method('save');
		$this->expectException(ApiException::class);
		$this->service->rename(1, ' belegt ');
	}

	public function testRenameSameNameKeepsId(): void {
		$org = $this->org(1, 'DPSG');
		$this->orgs->method('find')->willReturn($org);
		$this->orgs->method('findByNameLc')->willReturn($org);
		$this->orgs->expects($this->once())->method('save')->willReturn($org);
		$this->assertSame($org, $this->service->rename(1, 'dpsg'));
	}

	public function testRemoveRequiresWritePermission(): void {
		$this->perm->expects($this->once())->method('require')->with('training.types.write')
			->willThrowException(new ForbiddenException('No permission'));
		$this->orgs->expects($this->never())->method('detach');
		$this->expectException(ForbiddenException::class);
		$this->service->remove(1);
	}

	public function testRemoveDetachesReferencesInsideTransaction(): void {
		$org = $this->org(3, 'DPSG');
		$this->orgs->method('find')->willReturn($org);
		$this->orgs->expects($this->once())->method('detach')->with(3);
		$this->orgs->expects($this->once())->method('remove')->with($org);
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');
		$this->service->remove(3);
	}

	public function testRemoveRollsBackOnFailure(): void {
		$this->orgs->method('find')->willReturn($this->org(3, 'DPSG'));
		$this->orgs->method('remove')->willThrowException(new \RuntimeException('delete failed'));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');
		$this->expectException(\RuntimeException::class);
		$this->service->remove(3);
	}

	public function testUsageRequiresWritePermission(): void {
		$this->perm->expects($this->once())->method('require')->with('training.types.write')
			->willThrowException(new ForbiddenException('No permission'));
		$this->expectException(ForbiddenException::class);
		$this->service->usage();
	}

	public function testUsageMergesCounts(): void {
		$this->orgs->method('findAll')->willReturn([$this->org(1, 'A'), $this->org(2, 'B')]);
		$this->orgs->method('usageCounts')->willReturn([2 => 5]);
		$rows = $this->service->usage();
		$this->assertSame(0, $rows[0]['usage']);
		$this->assertSame(5, $rows[1]['usage']);
	}
}
