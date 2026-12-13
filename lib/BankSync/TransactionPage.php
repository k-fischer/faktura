<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

use OCA\Faktura\Payment\Import\BankTransaction;

/** Booked transactions of an account in a period. */
final class TransactionPage {
	/**
	 * @param list<BankTransaction> $transactions booked transactions only
	 * @param int $skipped pending, cancelled or unreadable transactions that were left out
	 */
	public function __construct(
		public readonly array $transactions,
		public readonly int $skipped = 0,
	) {
	}
}
