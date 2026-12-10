<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

/**
 * Deterministic JSON for hashing: object keys sorted recursively, no
 * whitespace, unescaped unicode and slashes. Lists keep their order.
 */
final class CanonicalJson {
	public static function encode(mixed $value): string {
		return json_encode(self::sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
	}

	public static function hash(mixed $value): string {
		return hash('sha256', self::encode($value));
	}

	private static function sort(mixed $value): mixed {
		if (is_float($value)) {
			throw new \InvalidArgumentException('Floats are not allowed in hashed data');
		}
		if (!is_array($value)) {
			return $value;
		}
		if (!array_is_list($value)) {
			ksort($value, SORT_STRING);
		}
		return array_map(self::sort(...), $value);
	}
}
