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
 * Phase 2: expense receipts and their lines (see docs/phase2-expenses.md).
 * Amounts in cents, rates ×10^6, dates as DATE, timestamps as BIGINT.
 */
class Version000800Date20261210010000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('faktura_expenses')) {
			return null;
		}

		$t = $schema->createTable('faktura_expenses');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('number', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('status', Types::STRING, ['length' => 16, 'default' => 'draft']);
		$t->addColumn('supplier_name', Types::STRING, ['length' => 255, 'default' => '']);
		$t->addColumn('supplier_vat_id', Types::STRING, ['length' => 32, 'notnull' => false]);
		$t->addColumn('supplier_country', Types::STRING, ['length' => 2, 'notnull' => false]);
		$t->addColumn('receipt_number', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('receipt_date', Types::DATE, ['notnull' => false]);
		$t->addColumn('paid_on', Types::DATE, ['notnull' => false]);
		$t->addColumn('payment_method', Types::STRING, ['length' => 16, 'notnull' => false]);
		$t->addColumn('currency', Types::STRING, ['length' => 3, 'default' => 'EUR']);
		$t->addColumn('net_total', Types::BIGINT, ['default' => 0]);
		$t->addColumn('tax_total', Types::BIGINT, ['default' => 0]);
		$t->addColumn('gross_total', Types::BIGINT, ['default' => 0]);
		$t->addColumn('deductible_tax', Types::BIGINT, ['default' => 0]);
		$t->addColumn('file_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('reverses_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('note', Types::TEXT, ['notnull' => false]);
		$t->addColumn('content_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('booked_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('booked_by', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('created_by', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
		$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['company_id', 'status', 'paid_on'], 'faktura_exp_paid');
		$t->addUniqueIndex(['company_id', 'number'], 'faktura_exp_number');

		$l = $schema->createTable('faktura_expense_lines');
		$l->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
		$l->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$l->addColumn('expense_id', Types::BIGINT, ['unsigned' => true]);
		$l->addColumn('position', Types::INTEGER, ['default' => 0]);
		$l->addColumn('category', Types::STRING, ['length' => 32]);
		$l->addColumn('description', Types::STRING, ['length' => 255, 'notnull' => false]);
		$l->addColumn('net', Types::BIGINT, ['default' => 0]);
		$l->addColumn('vat_rate_e6', Types::BIGINT, ['default' => 0]);
		$l->addColumn('tax', Types::BIGINT, ['default' => 0]);
		$l->addColumn('deductible', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
		$l->addColumn('private_percent_e6', Types::BIGINT, ['default' => 0]);
		$l->setPrimaryKey(['id']);
		$l->addIndex(['company_id', 'expense_id'], 'faktura_expl_exp');
		return $schema;
	}
}
