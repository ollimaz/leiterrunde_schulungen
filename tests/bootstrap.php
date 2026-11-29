<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */


if (!interface_exists(\OCP\IUser::class)) {
	eval('namespace OCP\\AppFramework\\Db; abstract class QBMapper {} abstract class Entity {
		public function __call(string $name, array $args) {
			if (str_starts_with($name, "get")) { $p = lcfirst(substr($name, 3)); return $this->$p ?? null; }
			if (str_starts_with($name, "set")) { $p = lcfirst(substr($name, 3)); $this->$p = $args[0] ?? null; return null; }
			throw new \Exception("Unknown method $name");
		}
		protected function addType(string $fieldName, string $type): void {}
	}');
	eval('namespace OCP; interface IUser { public function getUID(): ?string; public function getEMailAddress(): ?string; public function getDisplayName(): string; }');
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

if (!class_exists(\OCP\AppFramework\Db\QBMapper::class)) {
	eval('namespace OCP\\AppFramework\\Db; abstract class QBMapper {} abstract class Entity {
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
