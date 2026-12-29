<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense;

use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;

/**
 * Import VAT on goods from outside the EU. It is a line of the receipt of the
 * customs office or of the forwarder that is only VAT: net 0, the amount is
 * the tax. Duty and fees are ordinary lines beside it.
 *
 * It counts on the day of the import, whether the receipt is paid or not, so
 * the reports treat the import VAT of an expense apart from the rest.
 */
final class ImportVat {
	/** Paid to the customs office, also by a forwarder (AT § 12 Abs. 1 Z 2 lit. a UStG 1994, DE § 15 Abs. 1 S. 1 Nr. 2 UStG) */
	public const CUSTOMS = 'customs';
	/** Booked to the account at the tax office (AT § 12 Abs. 1 Z 2 lit. b, § 26 Abs. 3 Z 2 UStG 1994) */
	public const ACCOUNT = 'account';

	/** Whether a booked expense has import VAT: only these have a day of the import. */
	public static function has(Expense $expense): bool {
		return $expense->getVatCase() === null && $expense->getServiceOn() !== null;
	}

	/** @param list<ExpenseLine> $lines */
	public static function isIn(array $lines): bool {
		return array_filter($lines, static fn (ExpenseLine $l): bool => $l->getImportVat() !== null) !== [];
	}

	/**
	 * The import VAT of an expense, or the rest of it, as an expense of its
	 * own. Nothing of this is stored.
	 *
	 * @param list<ExpenseLine> $lines of the expense
	 * @return ?Expense null if there is nothing of it
	 */
	public static function share(Expense $expense, array $lines, bool $import, bool $smallBusiness): ?Expense {
		$withoutInputTax = ExpenseCalculator::withoutInputTax($expense, $lines, $smallBusiness);
		$share = clone $expense;
		$share->isImportVat = $import;
		$share->lines = array_values(array_filter($lines, static fn (ExpenseLine $l): bool => ($l->getImportVat() !== null) === $import));
		if ($share->lines === []) {
			return null;
		}
		$net = $tax = $deductible = 0;
		foreach ($share->lines as $line) {
			$net += $line->getNet();
			$tax += $line->getTax();
			$deductible += ExpenseCalculator::deductibleTax($line->getTax(), (bool)$line->getDeductible(), $line->getPrivatePercentE6(), $withoutInputTax);
		}
		$share->setNetTotal($net);
		$share->setTaxTotal($tax);
		$share->setGrossTotal($net + $tax);
		$share->setDeductibleTax($deductible);
		return $share;
	}
}
