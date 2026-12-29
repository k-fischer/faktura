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

/** Expenses for which the company owes the VAT itself (reverse charge, goods from the EU). */
class Version001410Date20261228160000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$expenses = $schema->getTable('faktura_expenses');
		if ($expenses->hasColumn('vat_case')) {
			return null;
		}
		$expenses->addColumn('vat_case', Types::STRING, ['length' => 20, 'notnull' => false]);
		$expenses->addColumn('service_on', Types::DATE, ['notnull' => false]);
		$lines = $schema->getTable('faktura_expense_lines');
		foreach ([$expenses, $lines] as $table) {
			$table->addColumn('owed_tax', Types::BIGINT, ['default' => 0]);
			$table->addColumn('owed_deductible', Types::BIGINT, ['default' => 0]);
		}
		$schema->getTable('faktura_fixed_costs')->addColumn('vat_case', Types::STRING, ['length' => 20, 'notnull' => false]);
		return $schema;
	}
}
