<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Backup;

use OCA\Faktura\Db;

/**
 * Tables in a backup, in an order that a restore can insert them (master
 * data before the rows that point to it). Every table of the app belongs
 * here; BackupTablesTest fails when a migration adds one that is missing.
 */
final class BackupTables {
	/** table => entity class (for the column types) */
	public const TABLES = [
		'faktura_companies' => Db\Company::class,
		'faktura_company_users' => Db\CompanyUser::class,
		'faktura_number_ranges' => Db\NumberRange::class,
		'faktura_customers' => Db\Customer::class,
		'faktura_articles' => Db\Article::class,
		'faktura_bank_accounts' => Db\BankAccount::class,
		'faktura_creditors' => Db\Creditor::class,
		'faktura_documents' => Db\Document::class,
		'faktura_document_lines' => Db\DocumentLine::class,
		'faktura_document_taxes' => Db\DocumentTax::class,
		'faktura_recurring' => Db\Recurring::class,
		'faktura_payments' => Db\Payment::class,
		'faktura_dunnings' => Db\Dunning::class,
		'faktura_sepa_mandates' => Db\SepaMandate::class,
		'faktura_sepa_runs' => Db\SepaRun::class,
		'faktura_sepa_run_items' => Db\SepaRunItem::class,
		'faktura_bank_imports' => Db\BankImport::class,
		'faktura_bank_entries' => Db\BankEntry::class,
		'faktura_expenses' => Db\Expense::class,
		'faktura_expense_lines' => Db\ExpenseLine::class,
		'faktura_inbox_sources' => Db\InboxSource::class,
		'faktura_inbox_items' => Db\InboxItem::class,
		'faktura_audit_log' => Db\AuditLogEntry::class,
	];

	/**
	 * Passwords, encrypted with the secret of this Nextcloud. Useless
	 * anywhere else and not something to spread in backup copies: they are
	 * left empty and have to be entered again after a restore.
	 */
	public const REDACTED = [
		'faktura_companies' => ['mail_secret'],
		'faktura_inbox_sources' => ['secret'],
	];

	/** Columns holding Nextcloud file ids; the files go into the backup. */
	public const FILE_COLUMNS = [
		'faktura_documents' => ['pdf_file_id', 'xml_file_id'],
		'faktura_dunnings' => ['pdf_file_id'],
		'faktura_expenses' => ['file_id', 'source_file_id'],
	];

	/** Short name used for the files in the archive: faktura_documents -> documents */
	public static function shortName(string $table): string {
		return substr($table, strlen('faktura_'));
	}
}
