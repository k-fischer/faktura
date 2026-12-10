<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use OCA\Faktura\Money\Money;

/**
 * Result of parsing one import file. A CAMT.053 file may contain several
 * statements (accounts); they are flattened into one list of transactions.
 */
final class BankStatement {
	/**
	 * @param list<BankTransaction> $transactions
	 * @param list<ImportMessage> $warnings non-fatal problems the user should see (skipped rows, ...)
	 */
	public function __construct(
		public readonly array $transactions,
		public readonly ?string $accountIban = null,
		public readonly ?Money $openingBalance = null,
		public readonly ?Money $closingBalance = null,
		public readonly array $warnings = [],
	) {
	}
}
