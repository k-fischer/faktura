<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * Formats document numbers from a pattern.
 *
 * Tokens:
 *   {YYYY} four-digit year, {YY} two-digit year, {MM} month
 *   {N}, {NN}, ..., {NNNNNNNN} running number, zero-padded to the number of Ns
 *
 * Exactly one running-number token is required. A pattern containing a year
 * token implies a yearly reset of the counter (see usesYearlyReset()).
 */
final class NumberPattern {
	private const COUNTER = '/\{(N{1,8})\}/';
	private const MAX_LENGTH = 64;

	public function __construct(
		public readonly string $pattern,
	) {
		$count = preg_match_all(self::COUNTER, $pattern);
		if ($count !== 1) {
			throw new InvalidArgumentException('Number pattern needs exactly one counter token like {NNNN}: ' . $pattern);
		}
		$rest = preg_replace([self::COUNTER, '/\{(YYYY|YY|MM)\}/'], '', $pattern);
		if (str_contains($rest, '{') || str_contains($rest, '}')) {
			throw new InvalidArgumentException('Unknown token in number pattern: ' . $pattern);
		}
	}

	public function usesYearlyReset(): bool {
		return str_contains($this->pattern, '{YYYY}') || str_contains($this->pattern, '{YY}');
	}

	/**
	 * Year (0 without a year token) and counter of a number made with this
	 * pattern, or null for any other number.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	public function parse(string $number): ?array {
		$regex = '';
		foreach (preg_split('/(\{[A-Z]+\})/', $this->pattern, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
			$regex .= match (true) {
				$part === '{YYYY}' => '(?<year>\d{4})',
				$part === '{YY}' => '(?<short>\d{2})',
				$part === '{MM}' => '\d{2}',
				str_starts_with($part, '{N') => '(?<counter>\d{' . (strlen($part) - 2) . ',15})',
				default => preg_quote($part, '/'),
			};
		}
		if (preg_match('/^' . $regex . '$/DJ', $number, $m) !== 1) {
			return null;
		}
		$year = isset($m['year']) ? (int)$m['year'] : (isset($m['short']) ? 2000 + (int)$m['short'] : 0);
		return [$year, (int)$m['counter']];
	}

	public function format(int $counter, DateTimeInterface $date): string {
		if ($counter < 1) {
			throw new InvalidArgumentException('Counter must be positive');
		}
		$result = strtr($this->pattern, [
			'{YYYY}' => $date->format('Y'),
			'{YY}' => $date->format('y'),
			'{MM}' => $date->format('m'),
		]);
		$result = preg_replace_callback(
			self::COUNTER,
			static fn (array $m): string => str_pad((string)$counter, strlen($m[1]), '0', STR_PAD_LEFT),
			$result,
		);
		if (strlen($result) > self::MAX_LENGTH) {
			throw new InvalidArgumentException('Formatted number exceeds 64 characters');
		}
		return $result;
	}
}
