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
 * Id of the user's original receipt file. Booking replaces file_id with the
 * archived copy; the source id lets a folder import skip files that were
 * already turned into an expense.
 */
class Version000830Date20261210030000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_expenses');
		if ($table->hasColumn('source_file_id')) {
			return null;
		}
		$table->addColumn('source_file_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addIndex(['company_id', 'source_file_id'], 'faktura_exp_src_file');
		return $schema;
	}
}
