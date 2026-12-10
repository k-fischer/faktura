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
 * Mandate amendments of the reference and the creditor identifier: the
 * values the banks know are kept until the next collection reports them
 * (pain.008 OrgnlMndtId / OrgnlCdtrSchmeId). The run item remembers them so
 * that cancelling the file restores the amendment.
 */
class Version001000Date20261210140000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		foreach (['faktura_sepa_mandates', 'faktura_sepa_run_items'] as $name) {
			$table = $schema->getTable($name);
			foreach (['amended_from_reference', 'amended_from_creditor_id'] as $column) {
				if (!$table->hasColumn($column)) {
					$table->addColumn($column, Types::STRING, ['length' => 35, 'notnull' => false]);
					$changed = true;
				}
			}
		}
		return $changed ? $schema : null;
	}
}
