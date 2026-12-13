<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */


if (!interface_exists(\OCP\IUser::class)) {
	eval('namespace OCP\\AppFramework\\Db; abstract class QBMapper { public function __construct(...$args) {} public function insert($entity) { return $entity; } public function update($entity) { return $entity; } public function delete($entity) { return $entity; } } abstract class Entity {
		protected $id;
		public function __call(string $name, array $args) {
			if (str_starts_with($name, "get")) { $p = lcfirst(substr($name, 3)); return $this->$p ?? null; }
			if (str_starts_with($name, "set")) { $p = lcfirst(substr($name, 3)); $this->$p = $args[0] ?? null; return null; }
			throw new \Exception("Unknown method $name");
		}
		protected function addType(string $fieldName, string $type): void {}
	}');
	eval('namespace OCP; interface IUser { public function getUID(): ?string; public function getEMailAddress(): ?string; public function getDisplayName(): string; }');
	eval('namespace OCP; interface IUserManager { public function get(?string $uid); public function searchDisplayName(string $pattern, int $limit = 10); }');
	eval('namespace OCP; interface IGroupManager { public function groupExists(string $gid): bool; public function getUserGroupIds($user): array; public function search(string $search = "", int $limit = -1, int $offset = 0): array; }');
	eval('namespace OCP; interface IL10N { public function t(string $text, array $parameters = []): string; public function n(string $text_singular, string $text_plural, int $count, array $parameters = []): string; }');
	eval('namespace OCP; interface IAppConfig { public function getValueString(string $app, string $key, string $default = "", bool $lazy = false): string; public function setValueString(string $app, string $key, string $value, bool $sensitive = false): void; }');
	eval('namespace OCP; interface IConfig { public function getAppValue(string $app, string $key, string $default = ""): string; public function getUserValue(string $uid, string $app, string $key, string $default = ""): string; }');
	eval('namespace OCP\\AppFramework; class App {}');
	eval('namespace OCP\\AppFramework\\Bootstrap; interface IBootstrap {} interface IRegistrationContext {} interface IBootContext {}');
	eval('namespace OCP\\EventDispatcher; class Event {} interface IEventDispatcher { public function dispatchTyped(object $event): void; }');
}

if (!interface_exists(\OCP\IDBConnection::class)) {
	eval('namespace OCP; interface IDBConnection { public function beginTransaction(); public function commit(); public function rollBack(); }');
}

if (!interface_exists(\Psr\Log\LoggerInterface::class)) {
	eval('namespace Psr\\Log; interface LoggerInterface { public function error(string $message, array $context = []): void; }');
}

if (!interface_exists(\OCP\Files\File::class)) {
	eval('namespace OCP\\Files; interface File { public function delete(); }');
}

if (!interface_exists(\OCP\IRequest::class)) {
	eval('namespace OCP; interface IRequest { public function getParams(): array; public function getParam(string $key, $default = null); public function getUploadedFile(string $key); }');
}

if (!class_exists(\OCP\AppFramework\Controller::class)) {
	eval('namespace OCP\\AppFramework; class Controller { public function __construct(protected string $appName, protected $request) {} }');
}

if (!class_exists(\OCP\AppFramework\Http\JSONResponse::class)) {
	eval('namespace OCP\\AppFramework\\Http; class Response {} class JSONResponse extends Response { public function __construct(private $data = [], private int $status = 200) {} public function getData() { return $this->data; } public function getStatus(): int { return $this->status; } }');
}

if (!class_exists(\OCP\AppFramework\Http::class)) {
	eval('namespace OCP\\AppFramework; class Http { public const STATUS_CREATED = 201; public const STATUS_FORBIDDEN = 403; public const STATUS_NOT_FOUND = 404; public const STATUS_INTERNAL_SERVER_ERROR = 500; }');
}

if (!interface_exists(\OCP\L10N\IFactory::class)) {
	eval('namespace OCP\\L10N; interface IFactory { public function get(string $app); }');
}

if (!class_exists(\OCP\Server::class)) {
	eval('namespace OCP; class ServerL10N implements IL10N { public function t(string $text, array $parameters = []): string { return $parameters === [] ? $text : vsprintf($text, $parameters); } public function n(string $text_singular, string $text_plural, int $count, array $parameters = []): string { return vsprintf(str_replace("%n", (string)$count, $count === 1 ? $text_singular : $text_plural), $parameters); } } class ServerL10NFactory { public function get(string $app): ServerL10N { return new ServerL10N(); } } class Server { public static function get(string $class): ServerL10NFactory { return new ServerL10NFactory(); } }');
}

if (!class_exists(\OCP\AppFramework\Db\QBMapper::class)) {
	eval('namespace OCP\\AppFramework\\Db; abstract class QBMapper { public function __construct(...$args) {} public function insert($entity) { return $entity; } public function update($entity) { return $entity; } public function delete($entity) { return $entity; } } abstract class Entity {
		protected $id;
		public function __call(string $name, array $args) {
			if (str_starts_with($name, "get")) { $p = lcfirst(substr($name, 3)); return $this->$p ?? null; }
			if (str_starts_with($name, "set")) { $p = lcfirst(substr($name, 3)); $this->$p = $args[0] ?? null; return null; }
			throw new \Exception("Unknown method $name");
		}
		protected function addType(string $fieldName, string $type): void {}
	}');
}

spl_autoload_register(static function (string $class): void {
	foreach (['OCA\\LeiterrundeSchulungen\\' => __DIR__ . '/../lib/', 'OCA\\Leiterrunde\\' => __DIR__ . '/../../leiterrunde/lib/'] as $prefix => $dir) {
		if (str_starts_with($class, $prefix)) {
			$file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
			if (is_file($file)) {
				require_once $file;
			}
		}
	}
});
