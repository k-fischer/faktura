<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2027 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense;

use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * The single positions of an e-invoice, for splitting an expense that has one
 * line per VAT rate. Allowances and charges on the whole invoice are positions
 * of their own. They are only offered when they add up to the VAT breakdown.
 *
 * The VAT of the invoice is that of the sum, so that of the rounded positions
 * can differ by some cents. These are spread, at most one for each position,
 * and the expense keeps the VAT of the invoice.
 *
 * @phpstan-type Position array{kind: 'item'|'allowance'|'charge', description: string, amount: ?BigDecimal, category: string, rate: BigDecimal}
 */
final class InvoicePositions {
	/** The invoice has positions, but they do not add up to its VAT breakdown */
	public const MISMATCH = 'mismatch';
	/** More than an expense can have lines */
	public const TOO_MANY = 'too_many';

	/**
	 * One entry of the breakdown belongs to each suggested expense line; "charged" is the rate of that line.
	 *
	 * @param list<array{basis: BigDecimal, tax: BigDecimal, category: string, rate: BigDecimal, charged: BigDecimal}> $breakdown
	 * @param list<Position> $positions amounts as on the invoice, an allowance is negative
	 * @param bool $negative credit note
	 * @return array{totals: list<string>, problem: ?string,
	 *     items: list<array{line: int, kind: string, description: string, amount: string, vatRate: string, tax: string}>}|null
	 *     totals: net amounts of the suggested lines; line: the one a position belongs to. Null: nothing to split.
	 */
	public static function of(array $breakdown, array $positions, bool $negative): ?array {
		// Lines without an amount are only text
		$positions = array_values(array_filter($positions, static fn (array $p): bool => $p['amount'] === null || !$p['amount']->isZero()));
		if ($breakdown === [] || count($positions) < 2) {
			return null;
		}
		$totals = array_map(static fn (array $b): string => self::signed($b['basis'], $negative), $breakdown);
		if (count($positions) > ExpenseService::MAX_LINES) {
			return ['totals' => $totals, 'items' => [], 'problem' => self::TOO_MANY];
		}
		$items = [];
		foreach ($breakdown as $line => $b) {
			$own = array_filter($positions, static fn (array $p): bool => $p['category'] === $b['category'] && $p['rate']->isEqualTo($b['rate']));
			$positions = array_diff_key($positions, $own);
			$taxes = self::taxes($b, $own);
			if ($taxes === null) {
				return ['totals' => $totals, 'items' => [], 'problem' => self::MISMATCH];
			}
			foreach ($own as $i => $p) {
				$items[$i] = [
					'line' => $line, 'kind' => $p['kind'], 'description' => mb_substr($p['description'], 0, 255), 'amount' => self::signed($p['amount'] ?? BigDecimal::zero(), $negative),
					'vatRate' => self::trimZeros($b['charged']), 'tax' => self::signed($taxes[$i], $negative),
				];
			}
		}
		if ($positions !== []) {
			return ['totals' => $totals, 'items' => [], 'problem' => self::MISMATCH];
		}
		ksort($items);
		return ['totals' => $totals, 'items' => array_values($items), 'problem' => null];
	}

	/**
	 * VAT of the positions with one rate.
	 *
	 * @param array{basis: BigDecimal, tax: BigDecimal, charged: BigDecimal, ...} $b
	 * @param array<int, Position> $positions
	 * @return array<int, BigDecimal>|null null: net amounts or VAT do not add up
	 */
	private static function taxes(array $b, array $positions): ?array {
		$net = BigDecimal::zero();
		$open = $b['tax'];
		$taxes = $rests = [];
		foreach ($positions as $i => $p) {
			if ($p['amount'] === null) {
				return null;
			}
			$net = $net->plus($p['amount']);
			$exact = $p['amount']->multipliedBy($b['charged'])->dividedBy(100, 10, RoundingMode::HALF_UP);
			$taxes[$i] = $exact->toScale(2, RoundingMode::HALF_UP);
			$rests[$i] = $exact->minus($taxes[$i]);
			$open = $open->minus($taxes[$i]);
		}
		$cents = $open->multipliedBy(100)->toScale(0, RoundingMode::HALF_UP)->toInt();
		if (!$net->isEqualTo($b['basis']) || abs($cents) > count($positions) || ($cents !== 0 && $b['charged']->isZero())) {
			return null;
		}
		// First where rounding took or gave the most
		uasort($rests, static fn (BigDecimal $x, BigDecimal $y): int => $cents > 0 ? $y->compareTo($x) : $x->compareTo($y));
		foreach (array_slice(array_keys($rests), 0, abs($cents)) as $i) {
			$taxes[$i] = $taxes[$i]->plus($cents > 0 ? '0.01' : '-0.01');
		}
		return $taxes;
	}

	private static function signed(BigDecimal $value, bool $negative): string {
		return (string)($negative ? $value->negated() : $value)->toScale(2, RoundingMode::HALF_UP);
	}

	private static function trimZeros(BigDecimal $value): string {
		$s = (string)$value;
		return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
	}
}
