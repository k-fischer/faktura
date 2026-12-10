<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use InvalidArgumentException;

/**
 * IBAN validation (ISO 13616): country-specific length plus the mod-97
 * check digits. Only countries of the SEPA scheme area are known; an IBAN
 * from any other country is rejected because it cannot be used for SEPA.
 */
final class Iban {
	/**
	 * IBAN length per country (SWIFT IBAN registry) for the SEPA scheme
	 * countries. Crown dependencies (GG, JE, IM) use GB IBANs, French
	 * overseas departments and territories use FR IBANs.
	 *
	 * @var array<string, int>
	 */
	private const LENGTHS = [
		'AD' => 24, 'AL' => 28, 'AT' => 20, 'BE' => 16, 'BG' => 22, 'CH' => 21,
		'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DK' => 18, 'EE' => 20, 'ES' => 24,
		'FI' => 18, 'FR' => 27, 'GB' => 22, 'GI' => 23, 'GR' => 27, 'HR' => 21,
		'HU' => 28, 'IE' => 22, 'IS' => 26, 'IT' => 27, 'LI' => 21, 'LT' => 20,
		'LU' => 20, 'LV' => 21, 'MC' => 27, 'MD' => 24, 'ME' => 22, 'MK' => 19,
		'MT' => 31, 'NL' => 18, 'NO' => 15, 'PL' => 28, 'PT' => 25, 'RO' => 24,
		'RS' => 22, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27, 'VA' => 22,
	];

	/**
	 * SEPA countries outside the EEA. For debtor accounts there, the EPC
	 * rulebook requires the debtor's address and BIC in the collection.
	 * AL, MD, ME, MK and RS joined the SEPA scheme area in 2025/2026.
	 */
	private const NON_EEA = ['AD', 'AL', 'CH', 'GB', 'GI', 'MC', 'MD', 'ME', 'MK', 'RS', 'SM', 'VA'];

	/** Removes spaces and converts to upper case ("de89 3704 ..." -> "DE893704..."). */
	public static function normalize(string $iban): string {
		return strtoupper((string)preg_replace('/\s+/', '', $iban));
	}

	public static function isValid(string $iban): bool {
		$iban = self::normalize($iban);
		if (!preg_match('/^([A-Z]{2})[0-9]{2}[A-Z0-9]+$/', $iban, $m)) {
			return false;
		}
		$length = self::LENGTHS[$m[1]] ?? null;
		if ($length === null || strlen($iban) !== $length) {
			return false;
		}
		return self::mod97(substr($iban, 4) . substr($iban, 0, 4)) === 1;
	}

	/**
	 * Structure and check digits for an IBAN of any country (also outside
	 * SEPA, e.g. for a company's bank details): length is checked for the
	 * SEPA countries we know, otherwise only the ISO 13616 bounds apply.
	 * Use isValid() where the account must be usable for SEPA.
	 */
	public static function isWellFormed(string $iban): bool {
		$iban = self::normalize($iban);
		if (!preg_match('/^([A-Z]{2})[0-9]{2}[A-Z0-9]{10,30}$/', $iban, $m)) {
			return false;
		}
		$length = self::LENGTHS[$m[1]] ?? null;
		if ($length !== null && strlen($iban) !== $length) {
			return false;
		}
		return self::mod97(substr($iban, 4) . substr($iban, 0, 4)) === 1;
	}

	/**
	 * @return string the normalized IBAN
	 * @throws InvalidArgumentException
	 */
	public static function assertValid(string $iban): string {
		if (!self::isValid($iban)) {
			throw new InvalidArgumentException('Invalid IBAN: ' . $iban);
		}
		return self::normalize($iban);
	}

	public static function countryCode(string $iban): string {
		return substr(self::normalize($iban), 0, 2);
	}

	public static function isSepaCountry(string $countryCode): bool {
		return isset(self::LENGTHS[strtoupper($countryCode)]);
	}

	public static function isOutsideEea(string $iban): bool {
		return in_array(self::countryCode($iban), self::NON_EEA, true);
	}

	/** "DE89370400440532013000" -> "DE89 3704 0044 0532 0130 00" */
	public static function format(string $iban): string {
		return trim(chunk_split(self::normalize($iban), 4, ' '));
	}

	/**
	 * ISO 7064 MOD 97-10 remainder of an alphanumeric string, letters
	 * replaced by 10..35. Processed in chunks so no big integers are needed.
	 * Also used for the creditor identifier (EPC262-08).
	 */
	public static function mod97(string $alphanumeric): int {
		$digits = '';
		foreach (str_split(strtoupper($alphanumeric)) as $char) {
			$digits .= ctype_digit($char) ? $char : (string)(ord($char) - 55);
		}
		$remainder = 0;
		foreach (str_split($digits, 7) as $chunk) {
			$remainder = (int)($remainder . $chunk) % 97;
		}
		return $remainder;
	}

	/** "AT02 **** 3600": country, check digits and the last four characters. */
	public static function mask(string $iban): string {
		$iban = strtoupper(str_replace(' ', '', $iban));
		if (strlen($iban) < 9) {
			return $iban;
		}
		return substr($iban, 0, 4) . ' **** ' . substr($iban, -4);
	}

	/**
	 * Whether two accounts are held at the same bank: by the BICs (first 8
	 * characters) when both are known, otherwise by the national bank code
	 * in the IBAN (AT: 5 digits, DE: 8 digits). Other countries without BICs
	 * count as different banks.
	 */
	public static function sameBank(string $a, ?string $bicA, string $b, ?string $bicB): bool {
		if ($bicA !== null && $bicA !== '' && $bicB !== null && $bicB !== '') {
			return strtoupper(substr($bicA, 0, 8)) === strtoupper(substr($bicB, 0, 8));
		}
		$a = self::normalize($a);
		$b = self::normalize($b);
		$length = ['AT' => 5, 'DE' => 8][substr($a, 0, 2)] ?? null;
		if ($length === null || substr($a, 0, 2) !== substr($b, 0, 2)) {
			return false;
		}
		return substr($a, 4, $length) === substr($b, 4, $length);
	}
}
