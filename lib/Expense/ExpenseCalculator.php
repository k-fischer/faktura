<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Amounts of an expense line. Receipts usually show gross amounts, so a gross
 * amount is split into net and VAT (commercial rounding, VAT = gross - net,
 * so the receipt total is kept exactly).
 */
final class ExpenseCalculator {
	/**
	 * @param int $amount cents, gross or net
	 * @param int $rateE6 VAT rate in percent ×10^6
	 * @return array{net: int, tax: int, gross: int}
	 */
	public static function split(int $amount, int $rateE6, bool $gross): array {
		$rate = BigDecimal::of(ScaledDecimal::toString($rateE6));
		if ($gross) {
			$net = Money::of(BigDecimal::of($amount)->multipliedBy(100)
				->dividedBy($rate->plus(100), 6, RoundingMode::HALF_UP)
				->dividedBy(100, 8, RoundingMode::UNNECESSARY))->getMinor();
			return ['net' => $net, 'tax' => $amount - $net, 'gross' => $amount];
		}
		$tax = Money::ofMinor($amount)->percentage($rate)->getMinor();
		return ['net' => $amount, 'tax' => $tax, 'gross' => $amount + $tax];
	}

	/**
	 * Input tax that can be deducted: none for small businesses or
	 * non-deductible lines, otherwise reduced by the private share.
	 */
	public static function deductibleTax(int $tax, bool $deductible, int $privatePercentE6, bool $smallBusiness): int {
		if ($smallBusiness || !$deductible || $tax === 0) {
			return 0;
		}
		$business = BigDecimal::of(100)->minus(BigDecimal::of(ScaledDecimal::toString($privatePercentE6)));
		return Money::ofMinor($tax)->percentage($business)->getMinor();
	}

	/**
	 * Business share of an amount (private share removed).
	 */
	public static function businessShare(int $amount, int $privatePercentE6): int {
		if ($privatePercentE6 === 0) {
			return $amount;
		}
		$business = BigDecimal::of(100)->minus(BigDecimal::of(ScaledDecimal::toString($privatePercentE6)));
		return Money::ofMinor($amount)->percentage($business)->getMinor();
	}
}
