<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Asset;

use InvalidArgumentException;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Depreciation schedule of one asset, in cents, year by year.
 *
 * - immediate: low-value asset, the whole cost in the year it is put into service
 * - linear: cost / useful life per year; the first year by the country rule
 *   (AT: full or half year, DE: by months)
 * - declining: a percentage of the remaining book value (first year by the
 *   same rule); switches to linear for the rest of the useful life as soon as
 *   that gives more (allowed in AT and DE)
 *
 * When the asset is sold or scrapped, the remaining book value at the start
 * of that year is written off in that year.
 */
final class Depreciation {
	public const IMMEDIATE = 'immediate';
	public const LINEAR = 'linear';
	public const DECLINING = 'declining';
	public const METHODS = [self::LINEAR, self::DECLINING, self::IMMEDIATE];

	/**
	 * @param int $cost acquisition cost in cents
	 * @param string $inService date put into service, YYYY-MM-DD
	 * @param float $decliningPercent rate for the declining method
	 * @param ?string $disposedOn date sold or scrapped
	 * @return list<array{year: int, opening: int, amount: int, closing: int, kind: string}>
	 *                                                                                       kind: first, regular, switch (first year linear after declining), last, disposal
	 */
	public static function schedule(int $cost, string $inService, int $usefulLifeYears, string $method, DepreciationRules $rules, float $decliningPercent = 0.0, ?string $disposedOn = null): array {
		if ($cost < 0 || !in_array($method, self::METHODS, true)) {
			throw new InvalidArgumentException('Invalid cost or method');
		}
		$startYear = (int)substr($inService, 0, 4);
		$disposalYear = $disposedOn !== null ? (int)substr($disposedOn, 0, 4) : null;
		if ($cost === 0) {
			return [];
		}
		if ($method === self::IMMEDIATE) {
			return [['year' => $startYear, 'opening' => $cost, 'amount' => $cost, 'closing' => 0, 'kind' => 'first']];
		}
		if ($usefulLifeYears < 1) {
			throw new InvalidArgumentException('Useful life must be at least one year');
		}
		$totalMonths = $usefulLifeYears * 12;
		$firstMonths = self::firstYearMonths($inService, $rules);

		$rows = [];
		$book = $cost;
		$used = 0;
		$linearMode = $method === self::LINEAR;
		for ($year = $startYear; $book > 0; $year++) {
			if ($disposalYear !== null && $year >= $disposalYear) {
				$rows[] = ['year' => $year, 'opening' => $book, 'amount' => $book, 'closing' => 0, 'kind' => 'disposal'];
				break;
			}
			$months = $year === $startYear ? $firstMonths : 12;
			$remaining = max($totalMonths - $used, 0);
			$kind = $year === $startYear ? 'first' : 'regular';
			if ($linearMode) {
				$amount = $method === self::LINEAR
					? self::part($cost, $months, $totalMonths)
					// after the switch: book value over the remaining months
					: ($remaining <= $months ? $book : self::part($book, $months, $remaining));
			} else {
				$declining = self::percent($book, $decliningPercent * $months / 12);
				$linear = $remaining <= $months ? $book : self::part($book, $months, $remaining);
				if ($linear > $declining && $year !== $startYear) {
					$linearMode = true;
					$kind = 'switch';
					$amount = $linear;
				} else {
					$amount = $declining;
				}
			}
			// The last year takes the rest; never below zero
			if ($remaining <= $months || $amount >= $book) {
				$amount = $book;
				$kind = $year === $startYear ? 'first' : 'last';
			}
			$rows[] = ['year' => $year, 'opening' => $book, 'amount' => $amount, 'closing' => $book - $amount, 'kind' => $kind];
			$book -= $amount;
			$used += $months;
			if ($year > $startYear + $usefulLifeYears + 1) {
				break; // safety net, the rest is taken above
			}
		}
		return $rows;
	}

	/** Depreciation in one year (0 outside the schedule). */
	public static function amountIn(array $schedule, int $year): int {
		foreach ($schedule as $row) {
			if ($row['year'] === $year) {
				return $row['amount'];
			}
		}
		return 0;
	}

	/** Book value at the end of a year. */
	public static function bookValueAt(int $cost, array $schedule, int $year): int {
		$value = $cost;
		foreach ($schedule as $row) {
			if ($row['year'] <= $year) {
				$value = $row['closing'];
			}
		}
		return $value;
	}

	/** Months counted in the first year. */
	public static function firstYearMonths(string $inService, DepreciationRules $rules): int {
		$month = (int)substr($inService, 5, 2);
		if ($rules->firstYear === DepreciationRules::FIRST_YEAR_HALF) {
			return $month <= 6 ? 12 : 6;
		}
		return 13 - $month;
	}

	private static function part(int $amount, int $months, int $ofMonths): int {
		return BigDecimal::of($amount)->multipliedBy($months)->dividedBy($ofMonths, 0, RoundingMode::HALF_UP)->toInt();
	}

	private static function percent(int $amount, float $percent): int {
		return BigDecimal::of($amount)->multipliedBy(BigDecimal::of((string)round($percent, 6)))->dividedBy(100, 0, RoundingMode::HALF_UP)->toInt();
	}
}
