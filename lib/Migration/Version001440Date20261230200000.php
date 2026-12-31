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

/** Invoices issued with another program: their number and the original PDF. */
class Version001440Date20261230200000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$documents = $schema->getTable('faktura_documents');
		if ($documents->hasColumn('external')) {
			return null;
		}
		$documents->addColumn('external', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		$documents->addColumn('external_number', Types::STRING, ['length' => 64, 'notnull' => false]);
		$documents->addColumn('external_file_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$documents->addColumn('external_file_name', Types::STRING, ['length' => 255, 'notnull' => false]);
		$documents->addColumn('external_sha256', Types::STRING, ['length' => 64, 'notnull' => false]);
		return $schema;
	}
}
