<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\BackgroundJob;

use OCA\Leiterrunde\Db\PersonMapper;
use OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper;
use OCA\Leiterrunde\Service\NotificationService;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\Leiterrunde\Service\StateService;
use OCA\LeiterrundeSchulungen\Service\TrainingApprovalService;
use OCA\LeiterrundeSchulungen\Service\TrainingStatusService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

class TrainingCheckJob extends TimedJob {
	private const NOTIFY_STATES = ['warn', 'fail', 'missing'];

	public function __construct(
		ITimeFactory $time,
		private PersonMapper $personMapper,
		private TrainingTypeMapper $typeMapper,
		private TrainingStatusService $statusService,
		private StateService $stateService,
		private NotificationService $notificationService,
		private SettingsService $settings,
		private \OCA\LeiterrundeSchulungen\Service\ModuleConfigService $moduleConfig,
		private TrainingApprovalService $approval,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		$at = new \DateTimeImmutable('today');
		$persons = $this->personMapper->findByStatuses(array_map('trim', explode(',', $this->moduleConfig->get('scope_statuses'))));
		$allTypes = $this->typeMapper->findAll(true);
		$typesById = [];
		foreach ($allTypes as $type) {
			$typesById[$type->getId()] = $type;
		}
		foreach ($persons as $person) {
			try {
				$this->checkPerson($person, $at, $typesById);
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde TrainingCheckJob: Fehler bei Person ' . $person->getId() . ': ' . $e->getMessage());
			}
		}
	}

	private function checkPerson($person, \DateTimeImmutable $at, array $typesById): void {
		$status = $this->statusService->personStatus($person, $at);
		foreach ($status['types'] as $t) {
			$recipients = $this->recipientsForType($typesById, (int)$t['type_id']);
			$this->handleCheck(
				$person, 'type:' . $t['type_id'], $t['state'],
				$recipients['groups'], $recipients['users'],
				'Training "' . $t['name'] . '"',
			);
		}
		foreach ($status['hours'] as $check) {
			$recipients = $this->recipientsForType($typesById, (int)$check['type_id']);
			$this->handleCheck(
				$person, 'hours:' . $check['type_id'], $check['state'],
				$recipients['groups'], $recipients['users'],
				'Hours account "' . $check['name'] . '"',
			);
		}
		$fz = $status['fz'];
		if (($fz['required'] ?? false) === true && isset($fz['type_id'])) {
			$recipients = $this->recipientsForType($typesById, (int)$fz['type_id']);
			$this->handleCheck(
				$person, 'type:' . $fz['type_id'], $fz['state'],
				$recipients['groups'], $recipients['users'],
				'Training "' . ($fz['name'] ?? "F\u{00fc}hrungszeugnis") . '"',
				false,
			);
		}
	}

	/** @param array<int, \OCA\LeiterrundeSchulungen\Db\TrainingType> $typesById */
	private function recipientsForType(array $typesById, int $typeId): array {
		$type = $typesById[$typeId] ?? null;
		if ($type === null) {
			return ['groups' => [], 'users' => []];
		}
		return $this->approval->viewerRecipients($type);
	}

	private function handleCheck($person, string $checkKey, string $newState, array $groups, array $users, string $checkLabel, bool $notifyPerson = true): void {
		$old = $this->stateService->transition('person', $person->getId(), $checkKey, $newState);
		if ($old === $newState) {
			return;
		}
		if (!in_array($newState, self::NOTIFY_STATES, true)) {
			return;
		}
		$extraUid = ($notifyPerson && $this->settings->getBool('notify_person')) ? $person->getNcUserId() : null;
		$name = trim($person->getFirstName() . ' ' . $person->getLastName());
		$subject = str_starts_with($checkKey, 'hours') ? 'hours_state' : 'training_state';
		$this->notificationService->notifyState(
			$subject,
			[
				'person_id' => $person->getId(),
				'first_name' => $person->getFirstName(),
				'last_name' => $person->getLastName(),
				'check_label' => $checkLabel,
				'state' => $newState,
			],
			$groups,
			$extraUid,
			$checkLabel . ': ' . $this->stateLabel($newState),
			"Hello,\n\nThe check \"{$checkLabel}\" for {$name} reached the status \"{$this->stateLabel($newState)}\".\n\nPlease check in the Leiterrunde app.\n",
			$users,
		);
	}

	private function stateLabel(string $state): string {
		return match ($state) {
			'ok' => 'OK',
			'warn' => 'Warnung',
			'fail' => 'Abgelaufen',
			'missing' => 'Fehlt',
			default => $state,
		};
	}
}
