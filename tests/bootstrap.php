<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Unit tests run without a Nextcloud server; OCP interfaces come from the
// nextcloud/ocp dev dependency. Integration tests (later) will bootstrap a
// real server inside the Docker dev environment.
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../vendor-scoped/vendor/autoload.php';

// nextcloud/ocp ships no autoloader. Unit tests that use OCP base classes
// (e.g. OCP\AppFramework\Db\Entity) load them from there.
spl_autoload_register(static function (string $class): void {
	if (str_starts_with($class, 'OCP\\') || str_starts_with($class, 'NCU\\')) {
		$file = __DIR__ . '/../vendor/nextcloud/ocp/' . str_replace('\\', '/', $class) . '.php';
		if (is_file($file)) {
			require_once $file;
		}
	}
});
