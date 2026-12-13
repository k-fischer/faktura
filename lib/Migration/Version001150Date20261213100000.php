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
 * Restore from a backup (docs/backup.md): restored audit entries get new
 * company and entity ids, but their hashes were computed over the original
 * ids. Those are kept here, so the hash chain of a restored company still
 * verifies. Empty for entries written in this Nextcloud.
 */
class Version001150Date20261213100000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_audit_log');
		if ($table->hasColumn('orig_company_id')) {
			return null;
		}
		$table->addColumn('orig_company_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$table->addColumn('orig_entity_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		return $schema;
	}
}
