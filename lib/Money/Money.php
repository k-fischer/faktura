<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Money;

use InvalidArgumentException;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\BigNumber;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Immutable monetary amount stored as an integer number of minor units (cents).
 *
 * Rounding to cents always uses commercial rounding (half away from zero),
 * which is RoundingMode::HALF_UP in brick/math. Negative amounts (credit
 * notes, cancellations) are therefore rounded symmetrically to positive ones.
 *
 * Floats are rejected on purpose: every input is either an int (minor units)
 * or a decimal string / BigNumber.
 */
final class Money {
	/** Number of decimal places for the supported currencies (EUR, CHF). */
	public const SCALE = 2;

	private function __construct(
		private readonly int $minor,
		private readonly string $currency,
	) {
	}

	public static function ofMinor(int $minor, string $currency = 'EUR'): self {
		return new self($minor, self::normalizeCurrency($currency));
	}

	public static function zero(string $currency = 'EUR'): self {
		return self::ofMinor(0, $currency);
	}

	/**
	 * Creates an amount from a decimal value in major units, e.g. "12.345".
	 * Values with more than two decimals are rounded commercially.
	 */
	public static function of(BigNumber|string|int $amount, string $currency = 'EUR'): self {
		$minor = BigDecimal::of($amount)
			->toScale(self::SCALE, RoundingMode::HALF_UP)
			->getUnscaledValue()
			->toInt();
		return self::ofMinor($minor, $currency);
	}

	public function getMinor(): int {
		return $this->minor;
	}

	public function getCurrency(): string {
		return $this->currency;
	}

	public function toDecimal(): BigDecimal {
		return BigDecimal::ofUnscaledValue($this->minor, self::SCALE);
	}

	/** Decimal string with exactly two places, e.g. "-12.50" (format used in e-invoices). */
	public function toDecimalString(): string {
		return (string)$this->toDecimal();
	}

	public function plus(self $other): self {
		$this->assertSameCurrency($other);
		return new self($this->minor + $other->minor, $this->currency);
	}

	public function minus(self $other): self {
		$this->assertSameCurrency($other);
		return new self($this->minor - $other->minor, $this->currency);
	}

	public function negated(): self {
		return new self(-$this->minor, $this->currency);
	}

	/**
	 * Multiplies by an exact decimal factor (quantity, percentage / 100, ...)
	 * and rounds the result to cents.
	 */
	public function multipliedBy(BigNumber|string|int $factor): self {
		$result = $this->toDecimal()->multipliedBy(BigDecimal::of($factor));
		return self::of($result, $this->currency);
	}

	/**
	 * Returns the given percentage of this amount, rounded to cents.
	 * Used for VAT: Money::of('100.00')->percentage('20') = 20.00.
	 */
	public function percentage(BigNumber|string|int $percent): self {
		$result = $this->toDecimal()
			->multipliedBy(BigDecimal::of($percent))
			->dividedBy(100, self::SCALE + 10, RoundingMode::UNNECESSARY);
		return self::of($result, $this->currency);
	}

	public function isZero(): bool {
		return $this->minor === 0;
	}

	public function isNegative(): bool {
		return $this->minor < 0;
	}

	public function compareTo(self $other): int {
		$this->assertSameCurrency($other);
		return $this->minor <=> $other->minor;
	}

	public function equals(self $other): bool {
		return $this->currency === $other->currency && $this->minor === $other->minor;
	}

	private function assertSameCurrency(self $other): void {
		if ($this->currency !== $other->currency) {
			throw new InvalidArgumentException(sprintf(
				'Currency mismatch: %s vs %s', $this->currency, $other->currency,
			));
		}
	}

	private static function normalizeCurrency(string $currency): string {
		$currency = strtoupper($currency);
		if (!preg_match('/^[A-Z]{3}$/', $currency)) {
			throw new InvalidArgumentException('Invalid ISO 4217 currency code: ' . $currency);
		}
		return $currency;
	}
}
