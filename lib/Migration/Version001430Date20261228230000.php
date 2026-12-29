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

/** Optional bank account holder for the company's invoice account. */
class Version001430Date20261228230000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$companies = $schema->getTable('faktura_companies');
		if ($companies->hasColumn('account_holder')) {
			return null;
		}
		$companies->addColumn('account_holder', Types::STRING, ['length' => 255, 'notnull' => false]);
		return $schema;
	}
}
