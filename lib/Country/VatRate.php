<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Country;

use DateTimeImmutable;

/**
 * A VAT rate valid within a date range (inclusive). Rates change over time,
 * so every document resolves its rates for its date of supply, never "today".
 */
final class VatRate {
	public function __construct(
		/** Stable key used in the database, e.g. "standard", "reduced_10". */
		public readonly string $key,
		/** UNCL 5305 category; standard and reduced rates are both "S" in EN 16931. */
		public readonly string $category,
		/** Rate in percent as decimal string. */
		public readonly string $rate,
		public readonly string $label,
		public readonly ?DateTimeImmutable $validFrom = null,
		public readonly ?DateTimeImmutable $validTo = null,
	) {
	}

	public function isValidOn(DateTimeImmutable $date): bool {
		$day = $date->format('Y-m-d');
		if ($this->validFrom !== null && $day < $this->validFrom->format('Y-m-d')) {
			return false;
		}
		if ($this->validTo !== null && $day > $this->validTo->format('Y-m-d')) {
			return false;
		}
		return true;
	}
}
