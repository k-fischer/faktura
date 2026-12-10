<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

final class InvoiceLine {
	public function __construct(
		public readonly int $position,
		public readonly string $name,
		public readonly ?string $description,
		/** decimal string */
		public readonly string $quantity,
		/** UN/ECE Rec 20 */
		public readonly string $unitCode,
		/** decimal string, before discount */
		public readonly string $unitPrice,
		/** decimal string, percent */
		public readonly string $discountPercent,
		public readonly string $vatCategory,
		/** decimal string, percent */
		public readonly string $vatRate,
		public readonly Money $netAmount,
	) {
	}

	/** Unit price after the line discount, as decimal string (BT-146). */
	public function netUnitPrice(): string {
		$factor = BigDecimal::one()->minus(BigDecimal::of($this->discountPercent)->dividedBy(100, 10, RoundingMode::UNNECESSARY));
		return (string)BigDecimal::of($this->unitPrice)->multipliedBy($factor)->toScale(6, RoundingMode::HALF_UP)->strippedOfTrailingZeros();
	}
}
