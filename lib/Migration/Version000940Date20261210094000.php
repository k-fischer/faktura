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
 * Payment means chosen for an invoice: null = automatic (direct debit when
 * the customer has a usable SEPA mandate, otherwise transfer), "transfer" or
 * "direct_debit".
 */
class Version000940Date20261210094000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_documents');
		if ($table->hasColumn('payment_means')) {
			return null;
		}
		$table->addColumn('payment_means', Types::STRING, ['length' => 16, 'notnull' => false]);
		return $schema;
	}
}
