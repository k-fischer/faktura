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
 * SEPA direct debit files (Phase 3).
 *
 * - companies.sepa_creditor_id: the creditor identifier (Gläubiger-ID / CID).
 * - faktura_sepa_runs: one row per generated pain.008 file, with the XML
 *   so it can be downloaded again.
 * - faktura_sepa_run_items: one row per collected invoice. It keeps the
 *   mandate state before the collection, so a file that was never sent to
 *   the bank can be cancelled and the mandates reset.
 */
class Version000900Date20261210090000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$companies = $schema->getTable('faktura_companies');
		if (!$companies->hasColumn('sepa_creditor_id')) {
			$companies->addColumn('sepa_creditor_id', Types::STRING, ['length' => 35, 'notnull' => false]);
		}

		if (!$schema->hasTable('faktura_sepa_runs')) {
			$t = $schema->createTable('faktura_sepa_runs');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('message_id', Types::STRING, ['length' => 35]);
			$t->addColumn('collection_date', Types::DATE);
			$t->addColumn('pain_version', Types::STRING, ['length' => 24]);
			// created | paid | cancelled
			$t->addColumn('status', Types::STRING, ['length' => 16, 'default' => 'created']);
			$t->addColumn('item_count', Types::INTEGER, ['default' => 0]);
			$t->addColumn('total', Types::BIGINT, ['default' => 0]);
			$t->addColumn('currency', Types::STRING, ['length' => 3, 'default' => 'EUR']);
			$t->addColumn('xml', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_by', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'message_id'], 'faktura_sepa_run_msg');
			$t->addIndex(['company_id', 'status'], 'faktura_sepa_run_status');
		}

		if (!$schema->hasTable('faktura_sepa_run_items')) {
			$t = $schema->createTable('faktura_sepa_run_items');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('run_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('document_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('mandate_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('amount', Types::BIGINT, ['default' => 0]);
			$t->addColumn('end_to_end_id', Types::STRING, ['length' => 35]);
			$t->addColumn('sequence_type', Types::STRING, ['length' => 4]);
			$t->addColumn('prev_sequence_state', Types::STRING, ['length' => 16]);
			$t->addColumn('prev_last_used_on', Types::DATE, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['run_id'], 'faktura_sepa_item_run');
			$t->addIndex(['company_id', 'document_id'], 'faktura_sepa_item_doc');
			$t->addIndex(['company_id', 'mandate_id'], 'faktura_sepa_item_mndt');
		}

		return $schema;
	}
}
