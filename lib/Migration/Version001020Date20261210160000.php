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
 * Peppol participant IDs ("<scheme>:<id>") of the company and of customers,
 * the electronic addresses (BT-34, BT-49) of the UBL export.
 */
class Version001020Date20261210160000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		foreach (['faktura_companies', 'faktura_customers'] as $name) {
			$table = $schema->getTable($name);
			if (!$table->hasColumn('peppol_id')) {
				$table->addColumn('peppol_id', Types::STRING, ['length' => 120, 'notnull' => false]);
				$changed = true;
			}
		}
		return $changed ? $schema : null;
	}
}
