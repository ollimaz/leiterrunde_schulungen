<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Controller\Api;

use OCA\Leiterrunde\AppInfo\Application;
use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\LeiterrundeSchulungen\Db\TrainingRecord;
use OCA\LeiterrundeSchulungen\Db\TrainingRecordMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingOrganisationMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingType;
use OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper;
use OCA\LeiterrundeSchulungen\Service\TrainingApprovalService;
use OCA\LeiterrundeSchulungen\Service\TrainingFormService;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Exception\ForbiddenException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\DocumentStorageService;
use OCA\Leiterrunde\Service\NotificationService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\Leiterrunde\Service\SettingsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class TrainingRecordsController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private TrainingRecordMapper $mapper,
		private TrainingTypeMapper $typeMapper,
		private DocumentStorageService $files,
		private AuditService $audit,
		private NotificationService $notifications,
		private SettingsService $settings,
		private \OCA\Leiterrunde\Db\PersonMapper $personMapper,
		private \OCA\LeiterrundeSchulungen\Service\TrainingSessionService $sessions,
		private TrainingApprovalService $approval,
		private TrainingOrganisationMapper $orgMapper,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function sessions(): JSONResponse {
		return $this->wrap(fn () => $this->sessions->index());
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function session(int $id): JSONResponse {
		return $this->wrap(fn () => $this->sessions->show($id));
	}

	#[NoAdminRequired]
	public function createSession(int $type_id, string $attended_date, float $hours, string $title, array $person_ids, ?string $notes = null, ?int $organisation_id = null): JSONResponse {
		return $this->wrap(fn () => new JSONResponse(
			$this->sessions->create($type_id, $attended_date, $hours, $title, $person_ids, $notes, $organisation_id), Http::STATUS_CREATED
		));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(?int $person_id = null, ?int $type_id = null, ?string $status = null): JSONResponse {
		return $this->wrap(function () use ($person_id, $type_id, $status) {
			$own = $this->perm->currentPerson();
			$types = [];
			foreach ($this->typeMapper->findAll() as $type) {
				$types[$type->getId()] = $type;
			}
			return array_values(array_map(
				static fn ($r) => $r->jsonSerialize(),
				array_filter(
					$this->mapper->findFiltered($person_id, $type_id, $status),
					fn ($r) => ($own !== null && $own->getId() === $r->getPersonId())
						|| (isset($types[$r->getTypeId()]) && $this->approval->canViewType($types[$r->getTypeId()]))
				)
			));
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$record = $this->mapper->find($id);
			$this->assertCanView($record);
			return $record->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function create(
		int $person_id,
		int $type_id,
		string $attended_date,
		?float $hours = null,
		?int $validity_months = null,
		?string $title = null,
		?string $notes = null,
		?int $organisation_id = null,
	): JSONResponse {
		return $this->wrap(function () use ($person_id, $type_id, $attended_date, $hours, $validity_months, $title, $notes, $organisation_id) {
			$own = $this->perm->currentPerson();
			$isOwn = $own !== null && $own->getId() === $person_id;
			$type = $this->typeMapper->find($type_id);
			if ($isOwn) {
				$this->perm->require('training.records.submitOwn');
				if (!$type->getAllowOwnSubmit()) {
					throw new ForbiddenException('This training type cannot be submitted by users');
				}
			} else {
				$this->approval->requireEditForType($type);
			}
			$this->personMapper->find($person_id);
			$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $attended_date);
			if ($d === false) {
				throw new ApiException('Invalid date (YYYY-MM-DD)', 422);
			}
			if ($hours !== null && (!is_finite($hours) || $hours < 0 || $hours > 9999.99)) {
				throw new ApiException('Invalid hours', 422);
			}
			if ($validity_months !== null && ($validity_months < 1 || $validity_months > 1200)) {
				throw new ApiException('Invalid validity override', 422);
			}
			$upload = $this->request->getUploadedFile('file');
			$hasUpload = is_array($upload) && !empty($upload['tmp_name']) && is_file($upload['tmp_name']);
			$user = $this->perm->requireLoggedIn();
			$r = new TrainingRecord();
			$r->setPersonId($person_id);
			$r->setTypeId($type_id);
			$r->setAttendedDate($d->format('Y-m-d'));
			$r->setHours(number_format((float)($hours ?? 0), 2, '.', ''));
			if ($validity_months !== null && $this->approval->canEditType($type)) {
				$r->setValidityMonths($validity_months);
			}
			$r->setTitle($title);
			$r->setNotes($notes);
			if ($organisation_id !== null) {
				$this->orgMapper->find($organisation_id);
				$r->setOrganisationId($organisation_id);
			}
			$r->setStatus('pending');
			$r->setCreatedBy($user->getUID());
			$r->setCreatedAt(time());
			TrainingFormService::validateRecord($type, $r);
			if ($hasUpload) {
				$vars = $this->docVars($person_id);

				$stored = $this->files->store('nachweis', $user->getUID(), $upload, $vars);
				$r->setFileId($stored['file_id']);
				$r->setFileOwner($stored['file_owner']);
				$r->setFileName($stored['file_name']);
			}
			$r = $this->mapper->insert($r);
			$this->audit->diff('training_record', $r->getId(), null, ['_action' => 'created'] + $r->jsonSerialize());
			if ($isOwn) {
				$recipients = $this->approval->approverRecipients($type);
				$this->notifications->notifyState(
					'record_submitted',
					['person_id' => $person_id, 'first_name' => $own->getFirstName(), 'last_name' => $own->getLastName()],
					$recipients['groups'],
					null,
					'New training record',
					"Hello,\n\n{$own->getFirstName()} {$own->getLastName()} submitted a record („{$type->getName()}“).\n",
					$recipients['users'],
				);
			}
			return new JSONResponse($r->jsonSerialize(), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function approve(int $id, ?string $decision_note = null): JSONResponse {
		return $this->wrap(function () use ($id, $decision_note) {
			$r = $this->mapper->find($id);
			$type = $this->typeMapper->find($r->getTypeId());
			$this->approval->requireForType($type);
			TrainingFormService::validateRecord($type, $r, true);
			if (($type->formConfig()['fields']['file'] ?? null) === TrainingType::FORM_MODE_REQUIRED) {
				try {
					if ($r->getFileOwner() === null) {
						throw new \RuntimeException('Missing file owner');
					}
					$this->files->get($r->getFileOwner(), $r->getFileId());
				} catch (\Throwable) {
					throw new ApiException('A required file is not available', 422);
				}
			}
			$before = $r->jsonSerialize();
			$r->setStatus('approved');
			$r->setDecidedBy($this->perm->requireLoggedIn()->getUID());
			$r->setDecidedAt(time());
			$r->setDecisionNote($decision_note);
			$r = $this->mapper->update($r);
			$this->audit->diff('training_record', $r->getId(), $before, $r->jsonSerialize());
			return $r->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function reject(int $id, ?string $decision_note = null): JSONResponse {
		return $this->wrap(function () use ($id, $decision_note) {
			$r = $this->mapper->find($id);
			$this->assertCanDecide($r);
			$before = $r->jsonSerialize();
			$r->setStatus('rejected');
			$r->setDecidedBy($this->perm->requireLoggedIn()->getUID());
			$r->setDecidedAt(time());
			$r->setDecisionNote($decision_note);
			$r = $this->mapper->update($r);
			$this->audit->diff('training_record', $r->getId(), $before, $r->jsonSerialize());
			return $r->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function reopen(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$r = $this->mapper->find($id);
			$this->assertCanDecide($r);
			if (!in_array($r->getStatus(), ['approved', 'rejected'], true)) {
				throw new ApiException('Only approved or rejected records can be reopened', 409);
			}
			$before = $r->jsonSerialize();
			$r->setStatus('pending');
			$r->setDecidedBy(null);
			$r->setDecidedAt(null);
			$r->setDecisionNote(null);
			$r = $this->mapper->update($r);
			$this->audit->diff('training_record', $r->getId(), $before, $r->jsonSerialize());
			return $r->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function update(
		int $id,
		?int $type_id = null,
		?string $attended_date = null,
		?float $hours = null,
		?int $validity_months = null,
		?string $title = null,
		?string $notes = null,
		?int $organisation_id = null,
	): JSONResponse {
		return $this->wrap(function () use ($id, $type_id, $attended_date, $hours, $validity_months, $title, $notes, $organisation_id) {
			$r = $this->mapper->find($id);
			$this->assertCanMutate($r);
			\OCA\LeiterrundeSchulungen\Service\TrainingSessionService::assertRecordFields($r, $type_id, $attended_date, $hours, $title);
			$before = $r->jsonSerialize();
			if ($type_id !== null) {
				$targetType = $this->typeMapper->find($type_id);
				if ($type_id !== $r->getTypeId()) {
					if ($this->isOwnPendingRecord($r)) {
						if (!$targetType->getAllowOwnSubmit()) {
							throw new ForbiddenException('This training type cannot be submitted by users');
						}
					} else {
						$this->approval->requireEditForType($targetType);
					}
				}
				$r->setTypeId($type_id);
			}
			if ($attended_date !== null) {
				$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $attended_date);
				if ($d === false) {
					throw new ApiException('Invalid date (YYYY-MM-DD)', 422);
				}
				$r->setAttendedDate($d->format('Y-m-d'));
			}
			if ($hours !== null) {
				if (!is_finite($hours) || $hours < 0 || $hours > 9999.99) {
					throw new ApiException('Invalid hours', 422);
				}
				$r->setHours(number_format((float)$hours, 2, '.', ''));
			}
			if (array_key_exists('validity_months', $this->request->getParams())) {
				if ($validity_months !== null && ($validity_months < 1 || $validity_months > 1200)) {
					throw new ApiException('Invalid validity override', 422);
				}
				$this->approval->requireEditForType($this->typeMapper->find($r->getTypeId()));
				$r->setValidityMonths($validity_months);
			}
			if ($title !== null) {
				$r->setTitle($title);
			}
			if ($notes !== null) {
				$r->setNotes($notes);
			}
			// PATCH semantics: omitted leaves the value, explicit null clears it.
			if (array_key_exists('organisation_id', $this->request->getParams())) {
				if ($organisation_id !== null) {
					$this->orgMapper->find($organisation_id);
				}
				$r->setOrganisationId($organisation_id);
			}
			TrainingFormService::validateRecord($this->typeMapper->find($r->getTypeId()), $r);
			$r = $this->mapper->update($r);
			$this->audit->diff('training_record', $r->getId(), $before, $r->jsonSerialize());
			return $r->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$r = $this->mapper->find($id);
			$this->assertCanMutate($r);
			$before = $r->jsonSerialize();
			$this->mapper->delete($r);
			$this->removeStoredFile($r);
			$this->audit->diff('training_record', $id, $before, ['_action' => 'deleted']);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function file(int $id): Response {
		try {
			$r = $this->mapper->find($id);
			$this->assertCanView($r);
			if ($r->getFileId() === null || $r->getFileOwner() === null) {
				throw new ApiException('No file present', 404);
			}
			$file = $this->files->get($r->getFileOwner(), $r->getFileId());
			$res = new StreamResponse($file->fopen('rb'));
			$res->addHeader('Content-Type', $file->getMimeType());
			$res->addHeader('Content-Disposition', "inline; filename*=UTF-8''" . rawurlencode($r->getFileName() ?? 'nachweis'));
			$res->addHeader('X-Content-Type-Options', 'nosniff');
			return $res;
		} catch (ForbiddenException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\OCA\Leiterrunde\Exception\ApiException $e) {
			return new JSONResponse(['error' => $e->getMessage()], $e->getStatus());
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			return new JSONResponse(['error' => 'Nicht gefunden'], 404);
		}
	}

	#[NoAdminRequired]
	public function uploadFile(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$r = $this->mapper->find($id);
			$this->assertCanMutate($r);
			$upload = $this->request->getUploadedFile('file');
			if (!is_array($upload) || empty($upload['tmp_name']) || !is_file($upload['tmp_name'])) {
				throw new ApiException('No file uploaded', 422);
			}
			$user = $this->perm->requireLoggedIn();
			$stored = $this->files->store('nachweis', $user->getUID(), $upload, $this->docVars($r->getPersonId()));
			$before = $r->jsonSerialize();
			$this->removeStoredFile($r);
			$r->setFileId($stored['file_id']);
			$r->setFileOwner($stored['file_owner']);
			$r->setFileName($stored['file_name']);
			$r = $this->mapper->update($r);
			$this->audit->diff('training_record', $r->getId(), $before, $r->jsonSerialize());
			return $r->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function deleteFile(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$r = $this->mapper->find($id);
			$this->assertCanMutate($r);
			if ($r->getFileId() === null || $r->getFileOwner() === null) {
				throw new ApiException('No file present', 404);
			}
			$before = $r->jsonSerialize();
			$this->removeStoredFile($r);
			$r->setFileId(null);
			$r->setFileOwner(null);
			$r->setFileName(null);
			$r = $this->mapper->update($r);
			$this->audit->diff('training_record', $r->getId(), $before, $r->jsonSerialize());
			return $r->jsonSerialize();
		});
	}

	private function assertCanMutate(TrainingRecord $r): void {
		if ($this->isOwnPendingRecord($r)) {
			return;
		}
		$this->approval->requireEditForType($this->typeMapper->find($r->getTypeId()));
	}

	private function isOwnPendingRecord(TrainingRecord $r): bool {
		$own = $this->perm->currentPerson();
		return $own !== null && $own->getId() === $r->getPersonId()
			&& $r->getCreatedBy() === $this->perm->requireLoggedIn()->getUID()
			&& $r->getStatus() === 'pending';
	}

	private function assertCanDecide(TrainingRecord $r): void {
		$this->approval->requireForType($this->typeMapper->find($r->getTypeId()));
	}

	private function removeStoredFile(TrainingRecord $r): void {
		if ($r->getFileId() === null || $r->getFileOwner() === null) {
			return;
		}
		try {
			$this->files->get($r->getFileOwner(), $r->getFileId())->delete();
		} catch (\Throwable) {
		}
	}

	private function docVars(int $personId): array {
		return $this->files->personVars($this->personMapper, $personId) + ['typ' => ''];
	}

	private function assertCanView(TrainingRecord $r): void {
		$own = $this->perm->currentPerson();
		if ($own !== null && $own->getId() === $r->getPersonId()) {
			return;
		}
		$this->approval->requireViewForType($this->typeMapper->find($r->getTypeId()));
	}
}
