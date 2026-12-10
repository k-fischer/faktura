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
 * The bank account a direct debit file collects to. Its IBAN is the
 * creditor account in the pain.008 file and the payments booked from the
 * file get the account (booking export: G/L account of the bank account).
 */
class Version000970Date20261210110000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_sepa_runs');
		if ($table->hasColumn('bank_account_id')) {
			return null;
		}
		$table->addColumn('bank_account_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		return $schema;
	}
}
