<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Tests;

use OCA\LeiterrundeSchulungen\Module\SchulungenModule;
use PHPUnit\Framework\TestCase;

class OverviewTilesTest extends TestCase {
	public function testTileIdsPresent(): void {
		$perm = $this->createMock(\OCA\Leiterrunde\Service\PermissionService::class);
		$perm->method('has')->willReturn(true);
		$perm->method('currentPerson')->willReturn(null);
		$status = $this->createMock(\OCA\LeiterrundeSchulungen\Service\TrainingStatusService::class);
		$status->method('betreuerCheck')->willReturn(['checks' => [], 'overall' => 'ok']);
		$status->method('statusMatrix')->willReturn([]);
		$records = $this->createMock(\OCA\LeiterrundeSchulungen\Db\TrainingRecordMapper::class);
		$records->method('findFiltered')->willReturn([]);
		$type = new \OCA\LeiterrundeSchulungen\Db\TrainingType();
		$type->setId(1);
		$types = $this->createMock(\OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper::class);
		$types->method('findAll')->willReturn([$type]);
		$approval = $this->createMock(\OCA\LeiterrundeSchulungen\Service\TrainingApprovalService::class);
		$approval->method('canApproveType')->willReturn(true);
		$l = $this->createMock(\OCP\IL10N::class);
		$l->method('t')->willReturnCallback(fn($s, $p = []) => $p ? vsprintf($s, $p) : $s);
		$l->method('n')->willReturnCallback(fn($s1, $s2, $n, $p = []) => vsprintf(str_replace('%n', (string)$n, $n === 1 ? $s1 : $s2), $p));
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('u1');
		$m = new SchulungenModule($status, $perm, $records, $types, $approval, $l);
		$tiles = $m->getOverviewTiles($user);
		$ids = array_map(static fn($t) => $t->id, $tiles);
		foreach (['training.pending', 'training.expiring', 'training.status'] as $id) {
			$this->assertContains($id, $ids);
		}
		$statusTile = array_values(array_filter($tiles, static fn($t) => $t->id === 'training.status'))[0];
		$this->assertSame('0 of 1 supervisors', $statusTile->kpi['label']);
	}

	public function testPendingTileOnlyCountsTypesTheApproverMayDecide(): void {
		$perm = $this->createMock(\OCA\Leiterrunde\Service\PermissionService::class);
		$perm->method('has')->willReturn(true);
		$perm->method('currentPerson')->willReturn(null);
		$status = $this->createMock(\OCA\LeiterrundeSchulungen\Service\TrainingStatusService::class);
		$status->method('statusMatrix')->willReturn([]);
		$allowedType = new \OCA\LeiterrundeSchulungen\Db\TrainingType();
		$allowedType->setId(1);
		$blockedType = new \OCA\LeiterrundeSchulungen\Db\TrainingType();
		$blockedType->setId(2);
		$types = $this->createMock(\OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper::class);
		$types->method('findAll')->willReturn([$allowedType, $blockedType]);
		$makeRecord = static function (int $id, int $typeId): \OCA\LeiterrundeSchulungen\Db\TrainingRecord {
			$r = new \OCA\LeiterrundeSchulungen\Db\TrainingRecord();
			$r->setId($id);
			$r->setTypeId($typeId);
			$r->setPersonId(1);
			$r->setAttendedDate('2026-12-01');
			return $r;
		};
		$records = $this->createMock(\OCA\LeiterrundeSchulungen\Db\TrainingRecordMapper::class);
		$records->method('findFiltered')->willReturn([$makeRecord(11, 1), $makeRecord(12, 2)]);
		$approval = $this->createMock(\OCA\LeiterrundeSchulungen\Service\TrainingApprovalService::class);
		$approval->method('canApproveType')->willReturnCallback(static fn($type) => $type === $allowedType);
		$l = $this->createMock(\OCP\IL10N::class);
		$l->method('t')->willReturnCallback(fn($s) => $s);
		$l->method('n')->willReturnCallback(fn($s1, $s2, $n) => (string)$n);
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('u1');
		$m = new SchulungenModule($status, $perm, $records, $types, $approval, $l);
		$pending = array_values(array_filter($m->getOverviewTiles($user), static fn($t) => $t->id === 'training.pending'))[0];
		$this->assertSame(1, $pending->count);
		$this->assertCount(1, $pending->items);
	}
}
