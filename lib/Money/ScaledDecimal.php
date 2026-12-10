<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Money;

use InvalidArgumentException;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\Exception\RoundingNecessaryException;

/**
 * Converts exact decimal values (quantities, unit prices, percentages) to
 * integers with a fixed scale of 6 decimals for storage, e.g. "4.9" -> 4900000.
 *
 * Why not a DECIMAL column: SQLite has no real decimal type and stores such
 * values as 8-byte floats, which silently loses precision beyond ~15 digits.
 * Scaled BIGINTs behave identically on SQLite, MySQL/MariaDB and PostgreSQL.
 *
 * Range with scale 6: +/- 9,223,372,036,854.775807
 */
final class ScaledDecimal {
	public const SCALE = 6;

	/**
	 * @throws InvalidArgumentException if the value has more than 6 decimals or is out of range
	 */
	public static function toInt(string $value): int {
		try {
			$unscaled = BigDecimal::of($value)->toScale(self::SCALE)->getUnscaledValue();
		} catch (RoundingNecessaryException) {
			throw new InvalidArgumentException(sprintf('Value "%s" has more than %d decimals', $value, self::SCALE));
		}
		if (!$unscaled->isLessThanOrEqualTo(PHP_INT_MAX) || !$unscaled->isGreaterThanOrEqualTo(PHP_INT_MIN)) {
			throw new InvalidArgumentException(sprintf('Value "%s" is out of range', $value));
		}
		return $unscaled->toInt();
	}

	/** Returns the shortest exact decimal string, e.g. 4900000 -> "4.9". */
	public static function toString(int $scaled): string {
		return (string)BigDecimal::ofUnscaledValue($scaled, self::SCALE)->strippedOfTrailingZeros();
	}
}
