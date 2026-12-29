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

/** E-mail address of a customer that only invoices and reminders go to. */
class Version001400Date20261228100000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$customers = $schema->getTable('faktura_customers');
		if ($customers->hasColumn('billing_email')) {
			return null;
		}
		$customers->addColumn('billing_email', Types::STRING, ['length' => 255, 'notnull' => false]);
		return $schema;
	}
}
