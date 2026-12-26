<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Runs before the migrations. The apps page replaces the files and migrates
 * in the same request. PHP's opcache notices changed files only after
 * opcache.revalidate_freq seconds (60 in the Docker images), and its reset
 * works from the next request on. The migrations would get the classes of the
 * version before and stop halfway (#268). Without opcache, PHP reads the new
 * files for the rest of this request.
 *
 * This class must not use other classes of the app, they can be old.
 */
class UseNewCode implements IRepairStep {
	public function getName(): string {
		return 'Use the new code of Faktura';
	}

	public function run(IOutput $output): void {
		// Can be switched off while running, but not on
		if (!function_exists('ini_set') || ini_set('opcache.enable', '0') === false) {
			$output->warning('Could not switch off the opcache for this update');
		}
	}
}
