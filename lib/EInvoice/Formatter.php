<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use DateTimeInterface;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Formats numbers, money and dates for printed documents in the document's
 * language. Works on decimal strings, never floats, and does not depend on
 * the intl extension so output is identical on every server.
 */
final class Formatter {
	private const SYMBOLS = ['EUR' => '€', 'CHF' => 'CHF', 'USD' => '$', 'GBP' => '£'];

	public function __construct(
		private string $language = 'de',
	) {
	}

	public function money(Money $money): string {
		$amount = $this->number($money->toDecimalString(), 2, 2);
		$symbol = self::SYMBOLS[$money->getCurrency()] ?? $money->getCurrency();
		return $this->language === 'en' ? $symbol . ' ' . $amount : $amount . ' ' . $symbol;
	}

	/**
	 * Formats a decimal string with grouping. Trailing zeros beyond
	 * $minDecimals are dropped, at most $maxDecimals are shown (HALF_UP).
	 */
	public function number(string $value, int $minDecimals = 0, int $maxDecimals = 6): string {
		$decimal = BigDecimal::of($value)->toScale($maxDecimals, RoundingMode::HALF_UP);
		$negative = $decimal->isNegative();
		[$int, $frac] = explode('.', (string)$decimal->abs()) + [1 => ''];
		$frac = rtrim($frac, '0');
		$frac = str_pad($frac, $minDecimals, '0');

		[$thousands, $point] = $this->language === 'en' ? [',', '.'] : ['.', ','];
		$int = strrev(implode($thousands, str_split(strrev($int), 3)));
		return ($negative ? '-' : '') . $int . ($frac === '' ? '' : $point . $frac);
	}

	public function percent(string $value): string {
		return $this->number($value, 0, 2) . ' %';
	}

	public function date(?DateTimeInterface $date): string {
		if ($date === null) {
			return '';
		}
		return $date->format($this->language === 'en' ? 'Y-m-d' : 'd.m.Y');
	}
}
