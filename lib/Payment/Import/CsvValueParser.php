<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use DateTimeImmutable;
use OCA\Faktura\Money\Money;

/**
 * Parses amounts and dates as they appear in bank CSV exports, without ever
 * going through floats.
 */
final class CsvValueParser {
	/**
	 * Accepts e.g. "1.234,56", "-1.234,56", "1.234,56-" (trailing minus, common
	 * in AT exports), "+12,00", "EUR 12,00", "(12.00)" (accounting negative).
	 *
	 * @throws InvalidValueException
	 */
	public static function amount(string $raw, string $currency, string $decimalSeparator, string $thousandsSeparator): Money {
		$value = str_replace(["\u{00A0}", "\u{202F}", ' ', "'"], '', trim($raw));
		$value = preg_replace('/^[A-Z]{3}|[A-Z]{3}$|€/u', '', $value) ?? '';
		$negative = false;
		if (preg_match('/^\((.*)\)$/', $value, $m)) {
			$negative = true;
			$value = $m[1];
		}
		if (preg_match('/^([+-])(.*)$/', $value, $m)) {
			$negative = $negative || $m[1] === '-';
			$value = $m[2];
		} elseif (preg_match('/^(.*)([+-])$/', $value, $m)) {
			$negative = $negative || $m[2] === '-';
			$value = $m[1];
		}
		$value = str_replace($thousandsSeparator, '', $value);
		if ($decimalSeparator !== '.') {
			$value = str_replace($decimalSeparator, '.', $value);
		}
		if (!preg_match('/^\d+(\.\d+)?$/', $value)) {
			throw new InvalidValueException('Invalid amount "%1$s"', [$raw]);
		}
		$money = Money::of($value, $currency);
		return $negative ? $money->negated() : $money;
	}

	/**
	 * @return string date as Y-m-d
	 * @throws InvalidValueException
	 */
	public static function date(string $raw, string $format): string {
		$raw = trim($raw);
		// "!" resets all fields not in the format, so no current time leaks in.
		$date = DateTimeImmutable::createFromFormat('!' . $format, $raw);
		$errors = DateTimeImmutable::getLastErrors();
		if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
			throw new InvalidValueException('Invalid date "%1$s" (expected %2$s)', [$raw, $format]);
		}
		return $date->format('Y-m-d');
	}
}
