<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use InvalidArgumentException;

/**
 * BIC format check (ISO 9362): 4 characters institution code, 2 letters
 * country code, 2 characters location, optionally 3 characters branch.
 *
 * Only the format is checked; whether the BIC exists is not knowable
 * offline. Since the IBAN-only rule (EEA, 2016) the BIC is optional in SEPA
 * files anyway; without one the generator writes "NOTPROVIDED".
 */
final class Bic {
	/** pain.008.001.08 BICFIDec2014Identifier (institution code may contain digits since 2014). */
	private const PATTERN = '/^[A-Z0-9]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/';

	/** pain.008.001.02 BICIdentifier (stricter, pre-2014 rules). */
	private const PATTERN_2009 = '/^[A-Z]{6}[A-Z2-9][A-NP-Z0-9]([A-Z0-9]{3})?$/';

	public static function normalize(string $bic): string {
		return strtoupper((string)preg_replace('/\s+/', '', $bic));
	}

	public static function isValid(string $bic): bool {
		return preg_match(self::PATTERN, self::normalize($bic)) === 1;
	}

	/** True if the BIC is also accepted by the older pain.008.001.02 schema. */
	public static function isValidFor2009Schema(string $bic): bool {
		return preg_match(self::PATTERN_2009, self::normalize($bic)) === 1;
	}

	/**
	 * @return string the normalized BIC
	 * @throws InvalidArgumentException
	 */
	public static function assertValid(string $bic): string {
		if (!self::isValid($bic)) {
			throw new InvalidArgumentException('Invalid BIC: ' . $bic);
		}
		return self::normalize($bic);
	}
}
