<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Automatic backup export of a company (docs/backup.md): its settings
 * (JSON, changed by owners) and the state of the last run (JSON, written by
 * the background job), kept apart so the job never overwrites a settings
 * change made while it runs.
 */
class Version001140Date20261211170000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_companies');
		if ($table->hasColumn('backup_settings')) {
			return null;
		}
		$table->addColumn('backup_settings', Types::TEXT, ['notnull' => false]);
		$table->addColumn('backup_state', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
