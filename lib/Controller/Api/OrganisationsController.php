<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Controller\Api;

use OCA\Leiterrunde\AppInfo\Application;
use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\LeiterrundeSchulungen\Service\OrganisationService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class OrganisationsController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private OrganisationService $service,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(?string $q = null, ?int $usage = null): JSONResponse {
		return $this->wrap(function () use ($q, $usage) {
			if ($usage !== null) {
				return $this->service->usage();
			}
			return $this->service->search($q !== null ? mb_substr($q, 0, 200) : null);
		});
	}

	#[NoAdminRequired]
	public function create(string $name): JSONResponse {
		return $this->wrap(function () use ($name) {
			$result = $this->service->createOrGet($name);
			return new JSONResponse($result['org']->jsonSerialize(),
				$result['created'] ? Http::STATUS_CREATED : Http::STATUS_OK);
		});
	}

	#[NoAdminRequired]
	public function update(int $id, string $name): JSONResponse {
		return $this->wrap(fn () => $this->service->rename($id, $name)->jsonSerialize());
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->service->remove($id);
			return ['ok' => true];
		});
	}
}
