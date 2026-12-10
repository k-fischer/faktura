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
 * Personal debtor account of a customer for the booking export (DATEV /
 * RZL), used when the company books customers on personal accounts instead
 * of one collective account.
 */
class Version001010Date20261210150000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_customers');
		if ($table->hasColumn('debtor_account')) {
			return null;
		}
		$table->addColumn('debtor_account', Types::STRING, ['length' => 9, 'notnull' => false]);
		return $schema;
	}
}
