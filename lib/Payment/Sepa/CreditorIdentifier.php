<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use InvalidArgumentException;

/**
 * SEPA creditor identifier (Gläubiger-Identifikationsnummer, CI).
 *
 * Structure (EPC262-08 "Creditor Identifier Overview"):
 *   positions 1-2  ISO country code
 *   positions 3-4  check digits
 *   positions 5-7  creditor business code (usually "ZZZ"; free, NOT part of the check)
 *   positions 8-   national identifier (max. 28 characters)
 *
 * Check digits: national identifier + country code + "00", letters replaced
 * by 10..35, mod 97; check = 98 - remainder (ISO 7064 MOD 97-10, as for IBANs).
 *
 * National identifiers of the countries this app targets:
 *   DE: 11 characters (issued by the Deutsche Bundesbank), total length 18
 *   AT: 11 characters (requested through the creditor's bank), total length 18
 */
final class CreditorIdentifier {
	/** @var array<string, int> total length for countries with a known national format */
	private const LENGTHS = [
		'AT' => 18,
		'DE' => 18,
	];

	public static function normalize(string $creditorId): string {
		return strtoupper((string)preg_replace('/\s+/', '', $creditorId));
	}

	public static function isValid(string $creditorId): bool {
		$ci = self::normalize($creditorId);
		if (!preg_match('/^([A-Z]{2})([0-9]{2})[A-Z0-9]{3}([A-Z0-9]{1,28})$/', $ci, $m)) {
			return false;
		}
		[, $country, $check, $national] = $m;
		if (!Iban::isSepaCountry($country)) {
			return false;
		}
		$expectedLength = self::LENGTHS[$country] ?? null;
		if ($expectedLength !== null && strlen($ci) !== $expectedLength) {
			return false;
		}
		return self::checkDigits($country, $national) === $check;
	}

	/**
	 * @return string the normalized creditor identifier
	 * @throws InvalidArgumentException
	 */
	public static function assertValid(string $creditorId): string {
		if (!self::isValid($creditorId)) {
			throw new InvalidArgumentException('Invalid SEPA creditor identifier: ' . $creditorId);
		}
		return self::normalize($creditorId);
	}

	/** Two-digit check number for a country code and national identifier. */
	public static function checkDigits(string $countryCode, string $nationalId): string {
		$remainder = Iban::mod97(strtoupper($nationalId . $countryCode) . '00');
		return sprintf('%02d', 98 - $remainder);
	}
}
