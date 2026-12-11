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
 * Own sender account of a company: SMTP settings (JSON) and the password,
 * encrypted with the instance secret. Without it, e-mails go out through
 * the mail server of Nextcloud as before.
 */
class Version001110Date20261211140000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_companies');
		if ($table->hasColumn('mail_account')) {
			return null;
		}
		$table->addColumn('mail_account', Types::TEXT, ['notnull' => false]);
		$table->addColumn('mail_secret', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
