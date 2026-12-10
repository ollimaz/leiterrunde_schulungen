<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'Api\\TrainingTypes#index', 'url' => '/api/training-types', 'verb' => 'GET'],
		['name' => 'Api\\TrainingTypes#create', 'url' => '/api/training-types', 'verb' => 'POST'],
		['name' => 'Api\\TrainingTypes#approverOptions', 'url' => '/api/training-types/approver-options', 'verb' => 'GET'],
		['name' => 'Api\\TrainingTypes#update', 'url' => '/api/training-types/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\TrainingTypes#destroy', 'url' => '/api/training-types/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Organisations#index', 'url' => '/api/organisations', 'verb' => 'GET'],
		['name' => 'Api\\Organisations#create', 'url' => '/api/organisations', 'verb' => 'POST'],
		['name' => 'Api\\Organisations#update', 'url' => '/api/organisations/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\Organisations#destroy', 'url' => '/api/organisations/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Training#status', 'url' => '/api/training/status', 'verb' => 'GET'],
		['name' => 'Api\\Training#check', 'url' => '/api/training/check', 'verb' => 'GET'],
		['name' => 'Api\\Training#personStatus', 'url' => '/api/persons/{id}/training-status', 'verb' => 'GET'],
		['name' => 'Api\\TrainingRecords#sessions', 'url' => '/api/training-sessions', 'verb' => 'GET'],
		['name' => 'Api\\TrainingRecords#create_session', 'url' => '/api/training-sessions', 'verb' => 'POST'],
		['name' => 'Api\\TrainingRecords#session', 'url' => '/api/training-sessions/{id}', 'verb' => 'GET'],
		['name' => 'Api\\TrainingRecords#index', 'url' => '/api/training-records', 'verb' => 'GET'],
		['name' => 'Api\\TrainingRecords#create', 'url' => '/api/training-records', 'verb' => 'POST'],
		['name' => 'Api\\TrainingRecords#show', 'url' => '/api/training-records/{id}', 'verb' => 'GET'],
		['name' => 'Api\\TrainingRecords#update', 'url' => '/api/training-records/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\TrainingRecords#destroy', 'url' => '/api/training-records/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\TrainingRecords#approve', 'url' => '/api/training-records/{id}/approve', 'verb' => 'POST'],
		['name' => 'Api\\TrainingRecords#reject', 'url' => '/api/training-records/{id}/reject', 'verb' => 'POST'],
		['name' => 'Api\\TrainingRecords#reopen', 'url' => '/api/training-records/{id}/reopen', 'verb' => 'POST'],
		['name' => 'Api\\TrainingRecords#file', 'url' => '/api/training-records/{id}/file', 'verb' => 'GET'],
		['name' => 'Api\\TrainingRecords#upload_file', 'url' => '/api/training-records/{id}/file', 'verb' => 'POST'],
		['name' => 'Api\\TrainingRecords#delete_file', 'url' => '/api/training-records/{id}/file', 'verb' => 'DELETE'],
		['name' => 'Api\\Fz#index', 'url' => '/api/fz', 'verb' => 'GET'],
		['name' => 'Api\\Fz#create', 'url' => '/api/fz', 'verb' => 'POST'],
		['name' => 'Api\\Fz#config', 'url' => '/api/fz/config', 'verb' => 'GET'],
		['name' => 'Api\\Fz#updateConfig', 'url' => '/api/fz/config', 'verb' => 'PUT'],
		['name' => 'Api\\Fz#approverOptions', 'url' => '/api/fz/approver-options', 'verb' => 'GET'],
		['name' => 'Api\\Fz#update', 'url' => '/api/fz/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\Fz#destroy', 'url' => '/api/fz/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Settings#show', 'url' => '/api/settings', 'verb' => 'GET'],
		['name' => 'Api\\Settings#update', 'url' => '/api/settings', 'verb' => 'PUT'],
	],
];
