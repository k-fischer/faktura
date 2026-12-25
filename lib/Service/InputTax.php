<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseMapper;

/**
 * When the input tax of an expense counts. With the service and the invoice,
 * so by receipt date (AT and DE); in Austria, for companies whose own VAT is
 * due when they are paid (Ist-Besteuerung), only once the invoice is paid as
 * well (§ 12 Abs. 1 Z 1 lit. a UStG 1994).
 *
 * Used by the VAT return and the booking export, so both contain the same.
 */
class InputTax {
	/** Booked since the payment matters; older expenses keep the receipt date, their returns are filed */
	public const RULE = 1;

	public function __construct(
		private ExpenseMapper $expenses,
		private CountryRegistry $countries,
	) {
	}

	/** Whether the company deducts input tax only when it has paid. */
	public function needsPayment(Company $company): bool {
		return (bool)$company->getVatCashBasis() && $this->countries->get($company->getCountryCode())->inputTaxNeedsPayment();
	}

	/** "Y-m-d", null as long as the payment is missing */
	public function day(Company $company, Expense $expense): ?string {
		if ($expense->getReversesId() !== null || $expense->getInputTaxRule() === null || !$this->needsPayment($company)) {
			return $expense->taxDate();
		}
		return $expense->getPaidOn() === null ? null : max($expense->taxDate(), substr($expense->getPaidOn(), 0, 10));
	}

	/**
	 * Booked expenses whose input tax counts in [from, to).
	 *
	 * @return list<Expense>
	 */
	public function between(Company $company, string $from, string $to): array {
		$companyId = (int)$company->getId();
		$found = $this->expenses->findForInputTax($companyId, $from, $to);
		if (!$this->needsPayment($company)) {
			return $found;
		}
		$found = [...array_filter($found, static fn (Expense $e): bool => $e->getReversesId() !== null), ...$this->expenses->findForInputTaxByPayment($companyId, $from, $to)];
		$found = array_filter($found, function (Expense $e) use ($company, $from, $to): bool {
			$day = $this->day($company, $e);
			return $day !== null && $day >= $from && $day < $to;
		});
		usort($found, static fn (Expense $a, Expense $b): int => $a->getId() <=> $b->getId());
		return $found;
	}

	/**
	 * Expenses with a receipt date before the day whose input tax does not
	 * count before it, because they were not paid by then.
	 *
	 * @return list<Expense>
	 */
	public function waiting(Company $company, string $to): array {
		if (!$this->needsPayment($company)) {
			return [];
		}
		return array_values(array_filter($this->expenses->findForInputTaxByPayment((int)$company->getId(), $to, $to),
			fn (Expense $e): bool => $e->getDeductibleTax() !== 0 && $e->getPaymentMethod() !== \OCA\Faktura\Db\Payment::OFFSET
				&& (($day = $this->day($company, $e)) === null || $day >= $to)));
	}
}
