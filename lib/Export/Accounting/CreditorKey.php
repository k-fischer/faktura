<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Export\Accounting;

use OCA\Faktura\Db\Expense;

/**
 * Identifies the supplier of an expense for its creditor account: by VAT ID
 * when known, otherwise by the name (case and spacing ignored).
 */
final class CreditorKey {
	public static function of(Expense $expense): string {
		$vatId = strtoupper((string)preg_replace('/[\s.\-]+/', '', (string)$expense->getSupplierVatId()));
		if ($vatId !== '') {
			return 'vat:' . $vatId;
		}
		$name = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $expense->getSupplierName())));
		return mb_substr('name:' . $name, 0, 191);
	}
}
