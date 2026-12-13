<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Dashboard;

use OCA\LeiterrundeSchulungen\AppInfo\Application;
use OCA\LeiterrundeSchulungen\Module\SchulungenModule;
use OCA\LeiterrundeSchulungen\Db\TrainingTypeMapper;
use OCA\LeiterrundeSchulungen\Service\TrainingApprovalService;
use OCA\Leiterrunde\Service\PermissionService;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IConditionalWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;

class NachweiseWidget implements IAPIWidgetV2, IConditionalWidget, IIconWidget, IWidget {
	public function __construct(
		private IURLGenerator $urlGenerator,
		private IUserSession $userSession,
		private IUserManager $userManager,
		private PermissionService $perm,
		private \OCA\LeiterrundeSchulungen\Module\SchulungenModule $module,
		private TrainingTypeMapper $typeMapper,
		private TrainingApprovalService $approval,
	) {
	}

	public function getId(): string { return 'leiterrunde-nachweise-pruefen'; }
	public function getTitle(): string { return 'Leiterrunde: review records'; }
	public function getOrder(): int { return 20; }
	public function getIconClass(): string { return 'icon-leiterrunde'; }
	public function getIconUrl(): string { return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')); }
	public function getUrl(): ?string { return $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.page.index'); }
	public function load(): void {}
	public function isEnabled(): bool {
		$uid = $this->userSession->getUser()?->getUID();
		if ($uid === null) {
			return false;
		}
		foreach ($this->typeMapper->findAll() as $type) {
			if ($this->approval->canApproveType($type, $uid)) {
				return true;
			}
		}
		return false;
	}
	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return new WidgetItems([], '', '');
		}
		$items = [];
		try {
			foreach ($this->module->getOverviewTiles($user) as $tile) {
				if ($tile->title !== 'Records to review') {
					continue;
				}
				foreach (array_slice($tile->items, 0, $limit) as $i) {
					$items[] = new WidgetItem((string)($i['label'] ?? ''), (string)($i['sublabel'] ?? ''));
				}
			}
		} catch (\Throwable) {
		}
		return new WidgetItems($items, '', '');
	}
}
