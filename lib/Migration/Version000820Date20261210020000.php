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

/** VAT on payments received (AT Ist-Besteuerung, DE Ist-Versteuerung) instead of on invoices. */
class Version000820Date20261210020000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_companies');
		if ($table->hasColumn('vat_cash_basis')) {
			return null;
		}
		$table->addColumn('vat_cash_basis', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		return $schema;
	}
}
