<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Integration tests run inside a real Nextcloud (see docker-compose.dev.yml)
// against its configured database:
//   docker compose -f docker-compose.dev.yml exec -u www-data nextcloud \
//     php custom_apps/faktura/vendor/bin/phpunit -c custom_apps/faktura/tests/phpunit.integration.xml
$serverRoot = getenv('NEXTCLOUD_ROOT') ?: '/var/www/html';
require_once $serverRoot . '/lib/base.php';
require_once __DIR__ . '/../vendor/autoload.php';

if (!\OCP\Server::get(\OCP\App\IAppManager::class)->isEnabledForAnyone('faktura')) {
	throw new RuntimeException('Enable the app first: occ app:enable faktura');
}
