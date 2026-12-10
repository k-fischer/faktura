<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

/**
 * A Peppol participant identifier, written as "<scheme>:<id>", e.g.
 * "9915:ATU12345678" (Austrian VAT ID) or "0204:991-12345-67" (German
 * Leitweg-ID). The scheme is a four digit code from the Electronic Address
 * Scheme (EAS) code list.
 */
final class PeppolId {
	/**
	 * EAS codes for VAT IDs, used when no explicit Peppol ID is stored.
	 * Only countries where the VAT ID is a common Peppol identifier.
	 */
	private const VAT_SCHEMES = [
		'AT' => '9915', 'DE' => '9930', 'BE' => '9925', 'NL' => '9944',
		'FR' => '9957', 'LU' => '9938',
	];

	private function __construct(
		public readonly string $scheme,
		public readonly string $id,
	) {
	}

	/** Parses "<scheme>:<id>"; null if the value is empty or malformed. */
	public static function parse(?string $value): ?self {
		$value = trim((string)$value);
		if (!preg_match('/^(\d{4}):(\S{1,100})$/', $value, $m)) {
			return null;
		}
		return new self($m[1], $m[2]);
	}

	public static function isValid(string $value): bool {
		return self::parse($value) !== null;
	}

	/** Derives an identifier from a VAT ID, if the country has an EAS scheme for it. */
	public static function fromVatId(?string $vatId): ?self {
		$vatId = strtoupper(str_replace(' ', '', trim((string)$vatId)));
		$scheme = self::VAT_SCHEMES[substr($vatId, 0, 2)] ?? null;
		return $scheme !== null && strlen($vatId) > 4 ? new self($scheme, $vatId) : null;
	}

	public function __toString(): string {
		return $this->scheme . ':' . $this->id;
	}
}
