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
 * Phase 1 data model (see docs/architecture.md).
 *
 * Conventions:
 * - money amounts: BIGINT minor units (cents)
 * - quantities, unit prices, percentages: BIGINT scaled by 10^6, suffix _e6
 *   (see OCA\Faktura\Money\ScaledDecimal; SQLite has no exact DECIMAL type)
 * - calendar dates: DATE ("Y-m-d" strings in PHP)
 * - timestamps: BIGINT unix seconds (DB-neutral)
 * - booleans must be nullable (Nextcloud requirement for Oracle support)
 * - every business table has company_id (multi-tenancy)
 *
 * Nextcloud runs migrations automatically on app:enable / occ upgrade and
 * records which versions have run in oc_migrations. Never edit a migration
 * that has been released; add a new one instead.
 */
class Version000100Date20261209190000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$this->createCompanies($schema);
		$this->createCompanyUsers($schema);
		$this->createCustomers($schema);
		$this->createArticles($schema);
		$this->createNumberRanges($schema);
		$this->createDocuments($schema);
		$this->createDocumentLines($schema);
		$this->createDocumentTaxes($schema);
		$this->createAuditLog($schema);

		return $schema;
	}

	private function createCompanies(ISchemaWrapper $schema): void {
		if ($schema->hasTable('faktura_companies')) {
			return;
		}
		$t = $schema->createTable('faktura_companies');
		$this->id($t);
		$t->addColumn('name', Types::STRING, ['length' => 255]);
		$t->addColumn('legal_form', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('country_code', Types::STRING, ['length' => 2]);
		$this->address($t);
		$t->addColumn('email', Types::STRING, ['length' => 255, 'notnull' => false]);
		$t->addColumn('phone', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('website', Types::STRING, ['length' => 255, 'notnull' => false]);
		$t->addColumn('vat_id', Types::STRING, ['length' => 32, 'notnull' => false]);
		$t->addColumn('tax_number', Types::STRING, ['length' => 32, 'notnull' => false]);
		$t->addColumn('register_number', Types::STRING, ['length' => 128, 'notnull' => false]);
		$t->addColumn('register_court', Types::STRING, ['length' => 128, 'notnull' => false]);
		$t->addColumn('small_business', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		$t->addColumn('currency', Types::STRING, ['length' => 3, 'default' => 'EUR']);
		$t->addColumn('iban', Types::STRING, ['length' => 34, 'notnull' => false]);
		$t->addColumn('bic', Types::STRING, ['length' => 11, 'notnull' => false]);
		$t->addColumn('bank_name', Types::STRING, ['length' => 128, 'notnull' => false]);
		$t->addColumn('receipts_folder', Types::STRING, ['length' => 1024, 'notnull' => false]);
		$this->timestamps($t);
		$t->setPrimaryKey(['id']);
	}

	private function createCompanyUsers(ISchemaWrapper $schema): void {
		if ($schema->hasTable('faktura_company_users')) {
			return;
		}
		$t = $schema->createTable('faktura_company_users');
		$this->id($t);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('user_id', Types::STRING, ['length' => 64]);
		$t->addColumn('role', Types::STRING, ['length' => 32, 'default' => 'owner']);
		$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true]);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['company_id', 'user_id'], 'faktura_cu_company_user');
		$t->addIndex(['user_id'], 'faktura_cu_user');
	}

	private function createCustomers(ISchemaWrapper $schema): void {
		if ($schema->hasTable('faktura_customers')) {
			return;
		}
		$t = $schema->createTable('faktura_customers');
		$this->id($t);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('customer_number', Types::STRING, ['length' => 32]);
		// business | consumer | public (public sector: XRechnung / Leitweg-ID)
		$t->addColumn('kind', Types::STRING, ['length' => 16, 'default' => 'business']);
		$t->addColumn('name', Types::STRING, ['length' => 255]);
		$t->addColumn('contact_name', Types::STRING, ['length' => 255, 'notnull' => false]);
		$this->address($t);
		$t->addColumn('country_code', Types::STRING, ['length' => 2]);
		$t->addColumn('email', Types::STRING, ['length' => 255, 'notnull' => false]);
		$t->addColumn('phone', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('vat_id', Types::STRING, ['length' => 32, 'notnull' => false]);
		$t->addColumn('buyer_reference', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('payment_terms_days', Types::INTEGER, ['notnull' => false]);
		$t->addColumn('notes', Types::TEXT, ['notnull' => false]);
		$t->addColumn('archived', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		$this->timestamps($t);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['company_id', 'customer_number'], 'faktura_cust_number');
	}

	private function createArticles(ISchemaWrapper $schema): void {
		if ($schema->hasTable('faktura_articles')) {
			return;
		}
		$t = $schema->createTable('faktura_articles');
		$this->id($t);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('article_number', Types::STRING, ['length' => 32, 'notnull' => false]);
		$t->addColumn('name', Types::STRING, ['length' => 255]);
		$t->addColumn('description', Types::TEXT, ['notnull' => false]);
		// UN/ECE Recommendation 20 unit code, e.g. H87 (piece), HUR (hour)
		$t->addColumn('unit_code', Types::STRING, ['length' => 8, 'default' => 'H87']);
		$this->scaled($t, 'unit_price_e6');
		// Key of a VatRate from the country module, e.g. "standard"
		$t->addColumn('vat_rate_key', Types::STRING, ['length' => 32, 'default' => 'standard']);
		$t->addColumn('archived', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		$this->timestamps($t);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['company_id'], 'faktura_art_company');
	}

	private function createNumberRanges(ISchemaWrapper $schema): void {
		if ($schema->hasTable('faktura_number_ranges')) {
			return;
		}
		$t = $schema->createTable('faktura_number_ranges');
		$this->id($t);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('document_type', Types::STRING, ['length' => 16]);
		// 0 = continuous range without yearly reset
		$t->addColumn('year', Types::INTEGER, ['default' => 0]);
		$t->addColumn('pattern', Types::STRING, ['length' => 64]);
		$t->addColumn('next_value', Types::BIGINT, ['unsigned' => true, 'default' => 1]);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['company_id', 'document_type', 'year'], 'faktura_nr_scope');
	}

	private function createDocuments(ISchemaWrapper $schema): void {
		if ($schema->hasTable('faktura_documents')) {
			return;
		}
		$t = $schema->createTable('faktura_documents');
		$this->id($t);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		// quote | invoice | credit_note
		$t->addColumn('type', Types::STRING, ['length' => 16]);
		$t->addColumn('status', Types::STRING, ['length' => 16, 'default' => 'draft']);
		// Assigned at finalization (invoices) or sending (quotes); NULL for drafts
		$t->addColumn('number', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('customer_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('referenced_document_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('issue_date', Types::DATE, ['notnull' => false]);
		$t->addColumn('service_date_from', Types::DATE, ['notnull' => false]);
		$t->addColumn('service_date_to', Types::DATE, ['notnull' => false]);
		$t->addColumn('due_date', Types::DATE, ['notnull' => false]);
		$t->addColumn('currency', Types::STRING, ['length' => 3, 'default' => 'EUR']);
		$t->addColumn('country_code', Types::STRING, ['length' => 2]);
		$t->addColumn('language', Types::STRING, ['length' => 5, 'default' => 'de']);
		$t->addColumn('small_business', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		$t->addColumn('title', Types::STRING, ['length' => 255, 'notnull' => false]);
		$t->addColumn('intro_text', Types::TEXT, ['notnull' => false]);
		$t->addColumn('outro_text', Types::TEXT, ['notnull' => false]);
		$t->addColumn('buyer_reference', Types::STRING, ['length' => 64, 'notnull' => false]);
		// JSON snapshots, frozen at finalization so later master data edits
		// never change an issued document
		$t->addColumn('customer_snapshot', Types::TEXT, ['notnull' => false]);
		$t->addColumn('company_snapshot', Types::TEXT, ['notnull' => false]);
		$t->addColumn('net_total', Types::BIGINT, ['default' => 0]);
		$t->addColumn('tax_total', Types::BIGINT, ['default' => 0]);
		$t->addColumn('gross_total', Types::BIGINT, ['default' => 0]);
		$t->addColumn('finalized_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('finalized_by', Types::STRING, ['length' => 64, 'notnull' => false]);
		// SHA-256 over the canonical document content at finalization
		$t->addColumn('content_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('pdf_file_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('xml_file_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('created_by', Types::STRING, ['length' => 64, 'notnull' => false]);
		$this->timestamps($t);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['company_id', 'type', 'number'], 'faktura_doc_number');
		$t->addIndex(['company_id', 'type', 'status'], 'faktura_doc_status');
		$t->addIndex(['company_id', 'customer_id'], 'faktura_doc_customer');
		$t->addIndex(['referenced_document_id'], 'faktura_doc_ref');
	}

	private function createDocumentLines(ISchemaWrapper $schema): void {
		if ($schema->hasTable('faktura_document_lines')) {
			return;
		}
		$t = $schema->createTable('faktura_document_lines');
		$this->id($t);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('document_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('position', Types::INTEGER);
		$t->addColumn('article_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('name', Types::STRING, ['length' => 255]);
		$t->addColumn('description', Types::TEXT, ['notnull' => false]);
		$this->scaled($t, 'quantity_e6');
		$t->addColumn('unit_code', Types::STRING, ['length' => 8, 'default' => 'H87']);
		$this->scaled($t, 'unit_price_e6');
		$this->scaled($t, 'discount_percent_e6');
		// UNCL 5305 category (S, Z, E, AE, K, G, O) and rate in percent
		$t->addColumn('vat_category', Types::STRING, ['length' => 4, 'default' => 'S']);
		$this->scaled($t, 'vat_rate_e6');
		$t->addColumn('vat_rate_key', Types::STRING, ['length' => 32, 'notnull' => false]);
		$t->addColumn('net_amount', Types::BIGINT, ['default' => 0]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['document_id', 'position'], 'faktura_line_doc');
	}

	private function createDocumentTaxes(ISchemaWrapper $schema): void {
		if ($schema->hasTable('faktura_document_taxes')) {
			return;
		}
		$t = $schema->createTable('faktura_document_taxes');
		$this->id($t);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('document_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('vat_category', Types::STRING, ['length' => 4]);
		$this->scaled($t, 'vat_rate_e6');
		$t->addColumn('base_amount', Types::BIGINT, ['default' => 0]);
		$t->addColumn('tax_amount', Types::BIGINT, ['default' => 0]);
		$t->addColumn('exemption_reason', Types::STRING, ['length' => 255, 'notnull' => false]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['document_id'], 'faktura_tax_doc');
	}

	private function createAuditLog(ISchemaWrapper $schema): void {
		if ($schema->hasTable('faktura_audit_log')) {
			return;
		}
		$t = $schema->createTable('faktura_audit_log');
		$this->id($t);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('entity_type', Types::STRING, ['length' => 32]);
		$t->addColumn('entity_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('action', Types::STRING, ['length' => 32]);
		$t->addColumn('payload', Types::TEXT, ['notnull' => false]);
		$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true]);
		// Hash chain per company: hash = sha256(prev_hash + canonical entry)
		$t->addColumn('prev_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
		$t->addColumn('hash', Types::STRING, ['length' => 64]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['company_id', 'id'], 'faktura_audit_company');
		$t->addIndex(['entity_type', 'entity_id'], 'faktura_audit_entity');
	}

	/** @param \Doctrine\DBAL\Schema\Table $t */
	private function id($t): void {
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
	}

	/** @param \Doctrine\DBAL\Schema\Table $t */
	private function address($t): void {
		$t->addColumn('street', Types::STRING, ['length' => 255, 'notnull' => false]);
		$t->addColumn('postal_code', Types::STRING, ['length' => 16, 'notnull' => false]);
		$t->addColumn('city', Types::STRING, ['length' => 128, 'notnull' => false]);
	}

	/** @param \Doctrine\DBAL\Schema\Table $t */
	private function scaled($t, string $name): void {
		$t->addColumn($name, Types::BIGINT, ['default' => 0]);
	}

	/** @param \Doctrine\DBAL\Schema\Table $t */
	private function timestamps($t): void {
		$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true]);
	}
}
