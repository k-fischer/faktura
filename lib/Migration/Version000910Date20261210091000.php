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
 * Collection date per direct debit transaction: an invoice is never
 * collected before the date announced on it, so one file can hold several
 * dates. Null for items created before this column (file date applies).
 */
class Version000910Date20261210091000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$items = $schema->getTable('faktura_sepa_run_items');
		if (!$items->hasColumn('collection_date')) {
			$items->addColumn('collection_date', Types::DATE, ['notnull' => false]);
			return $schema;
		}
		return null;
	}
}
