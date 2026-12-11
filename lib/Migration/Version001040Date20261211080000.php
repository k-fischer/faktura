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
 * Bank accounts of a customer (JSON list of holder, IBAN, BIC), offered
 * when a SEPA mandate is recorded. The mandate keeps its own copy of the
 * account, so later changes here never alter a signed mandate.
 */
class Version001040Date20261211080000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_customers');
		if ($table->hasColumn('bank_accounts')) {
			return null;
		}
		$table->addColumn('bank_accounts', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
