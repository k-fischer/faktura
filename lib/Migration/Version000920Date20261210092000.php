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
 * Date on which a direct debit came back (return debit / R-transaction).
 * Returned items no longer block their invoice from being collected again.
 */
class Version000920Date20261210092000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$items = $schema->getTable('faktura_sepa_run_items');
		if (!$items->hasColumn('returned_on')) {
			$items->addColumn('returned_on', Types::DATE, ['notnull' => false]);
			return $schema;
		}
		return null;
	}
}
