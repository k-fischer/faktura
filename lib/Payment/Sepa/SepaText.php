<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-FileCopyrightText: Andreas Hauffe and contributors (Vereinsbuchhaltung)
// SPDX-License-Identifier: AGPL-3.0-or-later

// Provenance: the transliteration approach and tables (German umlauts first,
// then accent stripping, typographic characters, whitelist replacement by a
// space, collapsing spaces) are adapted from
//   project: Vereinsbuchhaltung (Nextcloud app) by Andreas Hauffe
//   URL:     https://github.com/AndiMb/nc_vereinsbuchhaltung
//   file:    lib/Service/Sepa/SepaText.php (commit 2336dae2a6b2ef40d6374d3ee803c50ea874e961)
//   license: AGPL-3.0 (appinfo/info.xml: agpl)
// Changes: translated to English, Unicode NFD fallback for other accented
// letters, separate validation of identifiers (which are rejected rather than
// rewritten), empty names are rejected instead of replaced by a placeholder.

namespace OCA\Faktura\Payment\Sepa;

use InvalidArgumentException;
use Normalizer;

/**
 * Prepares texts for SEPA files.
 *
 * SEPA only guarantees the basic Latin character set of the EPC
 * implementation guidelines (EPC 217-08): a-z A-Z 0-9 / - ? : ( ) . , ' +
 * and space. Some national communities (e.g. the German DK) accept more
 * (umlauts, &, *, $, %), but a file may be forwarded across borders, so the
 * basic set is used everywhere.
 *
 * Free text (names, remittance information) is transliterated and truncated,
 * because a single invalid character or overlong field makes the bank reject
 * the whole file. Identifiers (MsgId, EndToEndId, mandate reference) are
 * validated instead: they are matched against bank returns later, so
 * silently changing them would break reconciliation.
 */
final class SepaText {
	/** Max70Text: creditor and debtor name */
	public const MAX_NAME = 70;
	/** Max140Text: unstructured remittance information (Ustrd) */
	public const MAX_REMITTANCE = 140;
	/** Max35Text: MsgId, PmtInfId, EndToEndId, MndtId */
	public const MAX_ID = 35;

	private const NOT_ALLOWED = "/[^A-Za-z0-9\\/\\-?:().,'+ ]/u";

	/** German convention first: "ü" must become "ue", not "u". */
	private const GERMAN = [
		'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue',
		'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue',
		'ß' => 'ss', 'ẞ' => 'SS',
	];

	private const SPECIAL = [
		// Common accented letters explicitly, so the result does not depend on
		// ext-intl (used below as a fallback for everything else)
		'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'ā' => 'a', 'ą' => 'a',
		'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'ď' => 'd',
		'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ę' => 'e', 'ě' => 'e',
		'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i',
		'ñ' => 'n', 'ń' => 'n', 'ň' => 'n',
		'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ō' => 'o', 'ő' => 'o',
		'ř' => 'r', 'ś' => 's', 'š' => 's', 'ş' => 's', 'ť' => 't',
		'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ū' => 'u', 'ů' => 'u', 'ű' => 'u',
		'ý' => 'y', 'ÿ' => 'y', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z',
		'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Å' => 'A', 'Ā' => 'A', 'Ą' => 'A',
		'Ç' => 'C', 'Ć' => 'C', 'Č' => 'C', 'Ď' => 'D',
		'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ē' => 'E', 'Ę' => 'E', 'Ě' => 'E',
		'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I', 'Ī' => 'I',
		'Ñ' => 'N', 'Ń' => 'N', 'Ň' => 'N',
		'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ō' => 'O', 'Ő' => 'O',
		'Ř' => 'R', 'Ś' => 'S', 'Š' => 'S', 'Ş' => 'S', 'Ť' => 'T',
		'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ū' => 'U', 'Ů' => 'U', 'Ű' => 'U',
		'Ý' => 'Y', 'Ź' => 'Z', 'Ż' => 'Z', 'Ž' => 'Z',
		'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'đ' => 'd', 'ł' => 'l', 'þ' => 'th',
		'Æ' => 'AE', 'Œ' => 'OE', 'Ø' => 'O', 'Đ' => 'D', 'Ł' => 'L', 'Þ' => 'TH',
		// Typographic characters from word processors. Written as code points
		// because several quotes look identical in an editor.
		"\u{201E}" => '', "\u{201C}" => '', "\u{201D}" => '', "\u{00AB}" => '', "\u{00BB}" => '', '"' => '',
		"\u{201A}" => "'", "\u{2018}" => "'", "\u{2019}" => "'",
		"\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...',
		"\u{00A0}" => ' ',
		'€' => 'EUR', '&' => '+', '_' => '-',
	];

	/** Transliterates to the SEPA basic Latin set and truncates to $maxLength. */
	public static function convert(string $value, int $maxLength): string {
		$converted = strtr($value, self::GERMAN);
		$converted = strtr($converted, self::SPECIAL);
		$converted = self::stripAccents($converted);
		$converted = (string)preg_replace(self::NOT_ALLOWED, ' ', $converted);
		$converted = trim((string)preg_replace('/ {2,}/', ' ', $converted));
		// After the whitelist only single-byte characters remain
		return rtrim(substr($converted, 0, $maxLength));
	}

	/**
	 * Name of a party (Max70Text, mandatory in the schema).
	 *
	 * @throws InvalidArgumentException if nothing remains after transliteration (e.g. a Cyrillic-only name)
	 */
	public static function name(string $value): string {
		$converted = self::convert($value, self::MAX_NAME);
		if ($converted === '') {
			throw new InvalidArgumentException('Name cannot be represented in the SEPA character set: ' . $value);
		}
		return $converted;
	}

	/** Unstructured remittance information (Ustrd, Max140Text). */
	public static function remittance(string $value): string {
		return self::convert($value, self::MAX_REMITTANCE);
	}

	/**
	 * Identifier rules of the EPC implementation guidelines: 1..35
	 * characters of the basic Latin set without space, not starting or
	 * ending with "/" and not containing "//".
	 */
	public static function isValidIdentifier(string $value, int $maxLength = self::MAX_ID): bool {
		return $value !== ''
			&& strlen($value) <= $maxLength
			&& preg_match("/^[A-Za-z0-9\\/\\-?:().,'+]+$/", $value) === 1
			&& !str_starts_with($value, '/')
			&& !str_ends_with($value, '/')
			&& !str_contains($value, '//');
	}

	/** @throws InvalidArgumentException */
	public static function assertIdentifier(string $value, string $field, int $maxLength = self::MAX_ID): string {
		if (!self::isValidIdentifier($value, $maxLength)) {
			throw new InvalidArgumentException(sprintf(
				'Invalid %s "%s": 1-%d characters of A-Z a-z 0-9 / - ? : ( ) . , \' + (no spaces, no leading/trailing or double "/")',
				$field, $value, $maxLength,
			));
		}
		return $value;
	}

	/** é -> e, č -> c, ... via Unicode decomposition; no-op without ext-intl. */
	private static function stripAccents(string $value): string {
		if (!class_exists(Normalizer::class)) {
			return $value;
		}
		$decomposed = Normalizer::normalize($value, Normalizer::FORM_D);
		if ($decomposed === false) {
			return $value;
		}
		return (string)preg_replace('/\p{Mn}+/u', '', $decomposed);
	}
}
