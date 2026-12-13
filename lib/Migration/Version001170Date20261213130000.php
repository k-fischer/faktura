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
 * Automatic bank sync (docs/bank-sync.md):
 * - faktura_companies.bank_sync_settings (JSON) and bank_sync_secret (the
 *   private key of the provider application, encrypted with ICrypto)
 * - faktura_bank_connections: one bank consent with its accounts
 */
class Version001170Date20261213130000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		$companies = $schema->getTable('faktura_companies');
		if (!$companies->hasColumn('bank_sync_settings')) {
			$companies->addColumn('bank_sync_settings', Types::TEXT, ['notnull' => false]);
			$companies->addColumn('bank_sync_secret', Types::TEXT, ['notnull' => false]);
			$changed = true;
		}
		if (!$schema->hasTable('faktura_bank_connections')) {
			$t = $schema->createTable('faktura_bank_connections');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['length' => 64]);
			$t->addColumn('provider', Types::STRING, ['length' => 16]);
			$t->addColumn('institution', Types::STRING, ['length' => 255]);
			$t->addColumn('country', Types::STRING, ['length' => 2]);
			$t->addColumn('psu_type', Types::STRING, ['length' => 16, 'default' => 'business']);
			// pending | active | expired | failed
			$t->addColumn('status', Types::STRING, ['length' => 16, 'default' => 'pending']);
			$t->addColumn('auth_state', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('auth_started_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('session_id', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('valid_until', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('accounts', Types::TEXT, ['notnull' => false]);
			$t->addColumn('notified', Types::STRING, ['length' => 16, 'notnull' => false]);
			$t->addColumn('running_since', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('last_sync_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('last_error', Types::TEXT, ['notnull' => false]);
			$t->addColumn('last_result', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id'], 'faktura_bconn_company');
			$t->addIndex(['status'], 'faktura_bconn_status');
			$t->addUniqueIndex(['auth_state'], 'faktura_bconn_state');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
