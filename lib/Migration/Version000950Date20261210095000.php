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
 * Mandate amendments: when the debtor's IBAN of a used mandate changes, the
 * old IBAN (and BIC) are kept until the next collection reports the
 * amendment to the banks (pain.008 AmdmntInd / AmdmntInfDtls). The run item
 * remembers them so that cancelling the file restores the amendment.
 */
class Version000950Date20261210095000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		foreach (['faktura_sepa_mandates', 'faktura_sepa_run_items'] as $name) {
			$table = $schema->getTable($name);
			if (!$table->hasColumn('amended_from_iban')) {
				$table->addColumn('amended_from_iban', Types::STRING, ['length' => 34, 'notnull' => false]);
				$table->addColumn('amended_from_bic', Types::STRING, ['length' => 11, 'notnull' => false]);
				$changed = true;
			}
		}
		return $changed ? $schema : null;
	}
}
