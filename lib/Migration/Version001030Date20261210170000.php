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
 * Personal creditor accounts for the booking export. Expenses have no
 * supplier master data, so a supplier is identified by a key derived from
 * its VAT ID or name (see CreditorKey).
 */
class Version001030Date20261210170000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('faktura_creditors')) {
			return null;
		}
		$t = $schema->createTable('faktura_creditors');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('supplier_key', Types::STRING, ['length' => 191]);
		$t->addColumn('name', Types::STRING, ['length' => 255]);
		$t->addColumn('account', Types::STRING, ['length' => 9]);
		$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
		$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['company_id', 'supplier_key'], 'faktura_cred_key');
		$t->addUniqueIndex(['company_id', 'account'], 'faktura_cred_account');
		return $schema;
	}
}
