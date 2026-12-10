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
 * Recurring invoices. A profile points to a template document (status
 * "template") that is copied into a new invoice for every period.
 */
class Version000400Date20261209230000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('faktura_recurring')) {
			return null;
		}
		$t = $schema->createTable('faktura_recurring');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('template_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('frequency', Types::STRING, ['length' => 16]);
		$t->addColumn('start_date', Types::DATE);
		$t->addColumn('next_date', Types::DATE, ['notnull' => false]);
		$t->addColumn('end_date', Types::DATE, ['notnull' => false]);
		// draft | finalize | send
		$t->addColumn('mode', Types::STRING, ['length' => 16, 'default' => 'draft']);
		$t->addColumn('active', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
		$t->addColumn('run_as', Types::STRING, ['length' => 64]);
		$t->addColumn('last_document_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('last_run_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('last_error', Types::STRING, ['length' => 1000, 'notnull' => false]);
		$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
		$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['company_id'], 'faktura_rec_company');
		$t->addIndex(['active', 'next_date'], 'faktura_rec_due');
		return $schema;
	}
}
