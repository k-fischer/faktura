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
 * Payments received for documents and dunning (payment reminders).
 *
 * - faktura_payments: one row per payment; bank imports (Phase 3) add rows
 *   with a fingerprint of the bank transaction to avoid duplicates.
 * - documents.paid_total / payment_status: cached sum, recalculated whenever
 *   a payment or credit note changes.
 * - faktura_dunnings: issued reminders, never changed afterwards.
 */
class Version000500Date20261209233000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('faktura_payments')) {
			$t = $schema->createTable('faktura_payments');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('document_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('amount', Types::BIGINT);
			$t->addColumn('paid_on', Types::DATE);
			$t->addColumn('method', Types::STRING, ['length' => 16, 'default' => 'transfer']);
			$t->addColumn('reference', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('transaction_fingerprint', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('created_by', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id', 'document_id'], 'faktura_pay_doc');
			$t->addIndex(['company_id', 'transaction_fingerprint'], 'faktura_pay_fp');
		}

		$documents = $schema->getTable('faktura_documents');
		if (!$documents->hasColumn('paid_total')) {
			$documents->addColumn('paid_total', Types::BIGINT, ['default' => 0]);
			// open | partial | paid (only meaningful for finalized documents)
			$documents->addColumn('payment_status', Types::STRING, ['length' => 16, 'default' => 'open']);
			$documents->addColumn('dunning_level', Types::INTEGER, ['default' => 0]);
		}

		$companies = $schema->getTable('faktura_companies');
		if (!$companies->hasColumn('dunning_settings')) {
			$companies->addColumn('dunning_settings', Types::TEXT, ['notnull' => false]);
		}

		if (!$schema->hasTable('faktura_dunnings')) {
			$t = $schema->createTable('faktura_dunnings');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('document_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('level', Types::INTEGER);
			$t->addColumn('issue_date', Types::DATE);
			$t->addColumn('deadline', Types::DATE);
			$t->addColumn('open_amount', Types::BIGINT);
			$t->addColumn('fee', Types::BIGINT, ['default' => 0]);
			$t->addColumn('interest', Types::BIGINT, ['default' => 0]);
			$t->addColumn('interest_rate_e6', Types::BIGINT, ['default' => 0]);
			$t->addColumn('snapshot', Types::TEXT);
			$t->addColumn('pdf_file_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('sent_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('created_by', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id', 'document_id'], 'faktura_dun_doc');
		}
		return $schema;
	}
}
