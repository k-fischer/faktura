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
 * Receipt inbox (docs/expense-inbox.md): sources that are checked in the
 * background (an IMAP mailbox or a folder in Nextcloud Files) and the
 * items taken from them, which keep every mail attachment or file from
 * being imported twice.
 */
class Version001100Date20261211080000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		if (!$schema->hasTable('faktura_inbox_sources')) {
			$t = $schema->createTable('faktura_inbox_sources');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			// Nextcloud user whose files receive the receipts and in whose name drafts are created
			$t->addColumn('user_id', Types::STRING, ['length' => 64]);
			$t->addColumn('type', Types::STRING, ['length' => 16]);
			$t->addColumn('name', Types::STRING, ['length' => 255]);
			$t->addColumn('enabled', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$t->addColumn('interval_minutes', Types::INTEGER, ['unsigned' => true, 'default' => 15]);
			$t->addColumn('settings', Types::TEXT, ['notnull' => false]);
			// IMAP password, encrypted with Nextcloud's ICrypto
			$t->addColumn('secret', Types::TEXT, ['notnull' => false]);
			// e.g. last seen UID of the mailbox
			$t->addColumn('state', Types::TEXT, ['notnull' => false]);
			$t->addColumn('running_since', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('last_run_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('last_error', Types::TEXT, ['notnull' => false]);
			$t->addColumn('last_result', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id'], 'faktura_inbox_src_company');
			$t->addIndex(['user_id'], 'faktura_inbox_src_user');
			$changed = true;
		}
		if (!$schema->hasTable('faktura_inbox_items')) {
			$t = $schema->createTable('faktura_inbox_items');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('source_id', Types::BIGINT, ['unsigned' => true]);
			// sha1 of message id + file hash (mail) or "file:<id>" (folder)
			$t->addColumn('item_key', Types::STRING, ['length' => 64]);
			$t->addColumn('file_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('file_name', Types::STRING, ['length' => 255]);
			// imported | duplicate | failed
			$t->addColumn('status', Types::STRING, ['length' => 16]);
			$t->addColumn('expense_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('sender', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('subject', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('message', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['source_id', 'item_key'], 'faktura_inbox_item_key');
			$t->addIndex(['company_id', 'file_hash'], 'faktura_inbox_item_hash');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
