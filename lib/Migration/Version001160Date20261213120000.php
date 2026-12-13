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
 * Asset register (Anlagenverzeichnis): fixed assets with their acquisition
 * cost and depreciation method; the schedule is computed, not stored.
 * expense_line_id links the booked receipt line the asset was bought with,
 * so the cash-basis summary counts the depreciation instead of the receipt.
 */
class Version001160Date20261213120000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('faktura_assets')) {
			return null;
		}
		$t = $schema->createTable('faktura_assets');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
		$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
		$t->addColumn('name', Types::STRING, ['length' => 255]);
		$t->addColumn('category', Types::STRING, ['length' => 32, 'default' => 'depreciation']);
		$t->addColumn('acquired_on', Types::STRING, ['length' => 10]);
		$t->addColumn('in_service_on', Types::STRING, ['length' => 10]);
		$t->addColumn('cost', Types::BIGINT);
		$t->addColumn('useful_life_years', Types::INTEGER, ['default' => 0]);
		$t->addColumn('method', Types::STRING, ['length' => 16, 'default' => 'linear']);
		$t->addColumn('declining_rate_e6', Types::BIGINT, ['default' => 0]);
		$t->addColumn('private_percent_e6', Types::BIGINT, ['default' => 0]);
		$t->addColumn('expense_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('expense_line_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$t->addColumn('disposed_on', Types::STRING, ['length' => 10, 'notnull' => false]);
		$t->addColumn('note', Types::TEXT, ['notnull' => false]);
		$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
		$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['company_id'], 'faktura_asset_company');
		$t->addUniqueIndex(['company_id', 'expense_line_id'], 'faktura_asset_line');
		return $schema;
	}
}
