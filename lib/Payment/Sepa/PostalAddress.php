<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use InvalidArgumentException;

/**
 * Structured postal address (PstlAdr). Unstructured address lines are not
 * supported: since November 2026 banks only accept structured or hybrid
 * addresses. Town and country are the minimum of a structured address.
 *
 * In SEPA direct debits the debtor address is only required when the
 * debtor's account is in a SEPA country outside the EEA (e.g. CH, GB).
 */
final class PostalAddress {
	public function __construct(
		public readonly string $countryCode,
		public readonly string $town,
		public readonly ?string $postalCode = null,
		public readonly ?string $street = null,
	) {
		if (!preg_match('/^[A-Z]{2}$/', $countryCode)) {
			throw new InvalidArgumentException('Invalid ISO 3166 country code: ' . $countryCode);
		}
		if (trim($town) === '') {
			throw new InvalidArgumentException('Town is required in a structured address');
		}
	}
}
