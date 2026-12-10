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
 * Public sector invoices (e-rechnung.gv.at): the supplier number the
 * customer assigned to us (ebInterface Biller/InvoiceRecipientsBillerID) and
 * the position number of the customer's order per document line
 * (ListLineItem/InvoiceRecipientsOrderReference/OrderPositionNumber).
 */
class Version000960Date20261210100000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		$customers = $schema->getTable('faktura_customers');
		if (!$customers->hasColumn('supplier_number')) {
			$customers->addColumn('supplier_number', Types::STRING, ['length' => 64, 'notnull' => false]);
			$changed = true;
		}
		$lines = $schema->getTable('faktura_document_lines');
		if (!$lines->hasColumn('order_position')) {
			$lines->addColumn('order_position', Types::STRING, ['length' => 32, 'notnull' => false]);
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
