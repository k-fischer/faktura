<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense;

use OCA\Faktura\Country\AbstractCountryModule;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;

/**
 * VAT the company owes itself as the customer: the supplier charges none, so
 * what is paid is the net amount (AT § 19 Abs. 1 second sentence and Art. 1
 * UStG 1994, DE §§ 13b and 1a UStG). Small businesses owe it too, but cannot
 * deduct it. Import VAT is no such case, see ImportVat. Not covered:
 * triangular transactions, new vehicles, and within the country transfers of
 * land, gas, electricity, certificates, gold and telecommunication (DE).
 */
final class OwedVat {
	public const SERVICE_EU = 'service_eu';
	public const SERVICE_NON_EU = 'service_non_eu';
	public const GOODS_EU = 'goods_eu';
	// Reverse charge within the country (AT § 19 Abs. 1a, 1b, 1d and 1e UStG 1994, DE § 13b Abs. 2 UStG)
	/** AT with the cleaning of buildings */
	public const CONSTRUCTION = 'construction';
	/** DE only */
	public const CLEANING = 'cleaning';
	/** Scrap and waste; AT also metals, laptops, tablets and game consoles */
	public const SCRAP = 'scrap';
	/** DE only */
	public const METALS = 'metals';
	/** Mobile phones and integrated circuits; DE also tablets and game consoles */
	public const DEVICES = 'devices';
	/** Goods owned as security; AT also property sold by court order */
	public const COLLATERAL = 'collateral';
	/** All cases; those a country has are the keys of its owedInputFields */
	public const CASES = [self::SERVICE_EU, self::SERVICE_NON_EU, self::GOODS_EU,
		self::CONSTRUCTION, self::CLEANING, self::SCRAP, self::METALS, self::DEVICES, self::COLLATERAL];

	/** VAT categories of e-invoices without VAT that is due by the buyer: goods from the EU */
	private const CATEGORY_GOODS = 'K';

	/**
	 * Countries the supplier may be in, from the address and the VAT ID. The
	 * prefix "EU" belongs to suppliers outside the EU, "EL" is Greece.
	 *
	 * @return list<string>
	 */
	public static function countries(?string $country, ?string $vatId): array {
		$vatId = strtoupper((string)preg_replace('/\s+/', '', (string)$vatId));
		$prefix = preg_match('/^[A-Z]{2}/', $vatId) === 1 ? substr($vatId, 0, 2) : null;
		return array_values(array_unique(array_filter([$country !== null ? strtoupper($country) : null, $prefix === 'EL' ? 'GR' : $prefix])));
	}

	/**
	 * Case of an e-invoice without VAT whose buyer owes the VAT; null when the
	 * supplier is not known. Within the country the invoice does not say which
	 * case it is: construction work is by far the most common one.
	 *
	 * @param string $category VAT category of the invoice: K (goods from the EU) or AE
	 */
	public static function suggest(string $category, ?string $country, ?string $vatId, string $companyCountry): ?string {
		$from = self::countries($country, $vatId);
		if ($from === [$companyCountry] && $category !== self::CATEGORY_GOODS) {
			return self::CONSTRUCTION;
		}
		if ($from === [] || in_array($companyCountry, $from, true)) {
			return null;
		}
		$eu = AbstractCountryModule::isEuCountry($from[0]);
		return match (true) {
			$category === self::CATEGORY_GOODS => $eu ? self::GOODS_EU : null,
			default => $eu ? self::SERVICE_EU : self::SERVICE_NON_EU,
		};
	}

	/** Bought without VAT from abroad, and nobody said that the company owes it. */
	public static function mayBeMissing(Expense $expense, ExpenseLine $line, string $companyCountry): bool {
		return $expense->getVatCase() === null && $line->getTax() === 0 && $line->getNet() !== 0
			&& array_diff(self::countries($expense->getSupplierCountry(), $expense->getSupplierVatId()), [$companyCountry]) !== [];
	}

	/**
	 * VAT owed for a line and the part of it that is input tax. The input tax
	 * is that of the business share.
	 *
	 * @return array{int, int} cents
	 */
	public static function of(int $net, int $rateE6, bool $deductible, int $privatePercentE6, bool $smallBusiness): array {
		$tax = ExpenseCalculator::split($net, $rateE6, false)['tax'];
		return [$tax, ExpenseCalculator::deductibleTax($tax, $deductible, $privatePercentE6, $smallBusiness)];
	}

	/** VAT owed that is part of the cost of what was bought, private share included. */
	public static function inCost(ExpenseLine $line): int {
		return $line->getOwedDeductible() !== 0 ? 0 : $line->getOwedTax();
	}

	/** Sums up the lines of an expense. @param list<ExpenseLine> $lines */
	public static function setTotals(Expense $expense, array $lines): void {
		$expense->setOwedTax(array_sum(array_map(static fn (ExpenseLine $l): int => $l->getOwedTax(), $lines)));
		$expense->setOwedDeductible(array_sum(array_map(static fn (ExpenseLine $l): int => $l->getOwedDeductible(), $lines)));
	}
}
