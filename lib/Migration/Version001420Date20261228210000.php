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

/** Lines of an expense that are import VAT. */
class Version001420Date20261228210000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$lines = $schema->getTable('faktura_expense_lines');
		if ($lines->hasColumn('import_vat')) {
			return null;
		}
		$lines->addColumn('import_vat', Types::STRING, ['length' => 20, 'notnull' => false]);
		return $schema;
	}
}
