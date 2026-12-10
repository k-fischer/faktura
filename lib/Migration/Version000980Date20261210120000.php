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
 * Return debits: the ISO reason code (e.g. MD06, AM04) on the bank entry and
 * the returned run item, and the draft expense created for a return fee.
 */
class Version000980Date20261210120000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		$entries = $schema->getTable('faktura_bank_entries');
		if (!$entries->hasColumn('return_reason')) {
			$entries->addColumn('return_reason', Types::STRING, ['length' => 35, 'notnull' => false]);
			$entries->addColumn('fee_expense_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$changed = true;
		}
		$items = $schema->getTable('faktura_sepa_run_items');
		if (!$items->hasColumn('return_reason')) {
			$items->addColumn('return_reason', Types::STRING, ['length' => 35, 'notnull' => false]);
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
