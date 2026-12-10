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
 * Bank statement imports (Phase 3).
 *
 * - faktura_bank_imports: one row per uploaded file, with counts for the
 *   import history.
 * - faktura_bank_entries: every imported transaction once per company
 *   (unique fingerprint), with its state: open (to be assigned), booked
 *   (payments recorded through PaymentService) or ignored.
 * - companies.bank_csv_mapping: the column mapping used for CSV files.
 */
class Version000710Date20261210000500 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('faktura_bank_imports')) {
			$t = $schema->createTable('faktura_bank_imports');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			// camt053 | csv | paypal
			$t->addColumn('source', Types::STRING, ['length' => 16]);
			$t->addColumn('filename', Types::STRING, ['length' => 255]);
			$t->addColumn('account_iban', Types::STRING, ['length' => 34, 'notnull' => false]);
			$t->addColumn('entry_count', Types::INTEGER, ['default' => 0]);
			$t->addColumn('duplicate_count', Types::INTEGER, ['default' => 0]);
			$t->addColumn('booked_count', Types::INTEGER, ['default' => 0]);
			$t->addColumn('warnings', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_by', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id', 'created_at'], 'faktura_bimp_company');
		}

		if (!$schema->hasTable('faktura_bank_entries')) {
			$t = $schema->createTable('faktura_bank_entries');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('import_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('fingerprint', Types::STRING, ['length' => 64]);
			$t->addColumn('source', Types::STRING, ['length' => 16]);
			$t->addColumn('booking_date', Types::DATE);
			$t->addColumn('value_date', Types::DATE, ['notnull' => false]);
			// cents, positive = money in, negative = money out
			$t->addColumn('amount', Types::BIGINT);
			$t->addColumn('currency', Types::STRING, ['length' => 3]);
			$t->addColumn('fee', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('counterparty_name', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('counterparty_iban', Types::STRING, ['length' => 34, 'notnull' => false]);
			$t->addColumn('counterparty_bic', Types::STRING, ['length' => 11, 'notnull' => false]);
			$t->addColumn('remittance', Types::TEXT, ['notnull' => false]);
			$t->addColumn('creditor_reference', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('end_to_end_id', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('bank_reference', Types::STRING, ['length' => 128, 'notnull' => false]);
			// open | booked | ignored
			$t->addColumn('status', Types::STRING, ['length' => 16, 'default' => 'open']);
			// customer of the booked documents; used to learn payer IBANs
			$t->addColumn('customer_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('resolved_by', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('resolved_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'fingerprint'], 'faktura_bent_fp');
			$t->addIndex(['company_id', 'status'], 'faktura_bent_status');
			$t->addIndex(['company_id', 'customer_id'], 'faktura_bent_customer');
		}

		$companies = $schema->getTable('faktura_companies');
		if (!$companies->hasColumn('bank_csv_mapping')) {
			$companies->addColumn('bank_csv_mapping', Types::TEXT, ['notnull' => false]);
		}

		return $schema;
	}
}
