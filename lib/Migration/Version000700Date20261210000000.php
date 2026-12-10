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
 * SEPA direct debit mandates (Lastschriftmandate).
 *
 * Conventions as in Version000100Date20261209190000 (BIGINT ids, DATE as
 * "Y-m-d", unix timestamps as BIGINT, company_id on every business table).
 *
 * The 36-month expiry (EPC rulebook: a mandate lapses when no collection has
 * been presented for 36 months) is not stored as a scheduled state change:
 * OCA\Faktura\Payment\Sepa\MandateLifecycle derives it from signed_on and
 * last_used_on, so `status` only records explicit transitions (revoked, or
 * expired once someone persisted the derived value).
 */
class Version000700Date20261210000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('faktura_sepa_mandates')) {
			return null;
		}

		$t = $schema->createTable('faktura_sepa_mandates');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('customer_id', Types::BIGINT, ['unsigned' => true]);
		// Unique mandate reference (MndtId), max. 35 characters of the SEPA
		// Latin subset, unique per creditor (= company)
		$t->addColumn('mandate_reference', Types::STRING, ['length' => 35]);
		$t->addColumn('debtor_name', Types::STRING, ['length' => 255]);
		$t->addColumn('debtor_iban', Types::STRING, ['length' => 34]);
		$t->addColumn('debtor_bic', Types::STRING, ['length' => 11, 'notnull' => false]);
		$t->addColumn('signed_on', Types::DATE);
		// CORE | B2B
		$t->addColumn('scheme', Types::STRING, ['length' => 8, 'default' => 'CORE']);
		// recurring | one_off (one-off mandates are collected once with OOFF)
		$t->addColumn('mandate_type', Types::STRING, ['length' => 16, 'default' => 'recurring']);
		// first (next collection FRST/OOFF) | recurring (next RCUR) | final (no further collection)
		$t->addColumn('sequence_state', Types::STRING, ['length' => 16, 'default' => 'first']);
		// Due date of the last presented collection; base of the 36-month expiry
		$t->addColumn('last_used_on', Types::DATE, ['notnull' => false]);
		// active | revoked | expired
		$t->addColumn('status', Types::STRING, ['length' => 16, 'default' => 'active']);
		$t->addColumn('revoked_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true]);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['company_id', 'mandate_reference'], 'faktura_sepa_mndt_ref');
		$t->addIndex(['company_id', 'customer_id', 'status'], 'faktura_sepa_mndt_cust');

		return $schema;
	}
}
