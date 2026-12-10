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
 * Sending documents by e-mail: when and to whom a document was last sent.
 * The full history (recipients, subject, attachment hashes) is in the audit log.
 */
class Version000200Date20261209210000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_documents');
		if ($table->hasColumn('sent_at')) {
			return null;
		}
		$table->addColumn('sent_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
		$table->addColumn('sent_to', Types::STRING, ['length' => 255, 'notnull' => false]);
		return $schema;
	}
}
