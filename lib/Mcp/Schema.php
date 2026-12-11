<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp;

/** Small helpers to write the JSON schemas of the tools. */
final class Schema {
	/**
	 * @param array<string, array<string, mixed>> $properties
	 * @param list<string> $required
	 * @return array<string, mixed>
	 */
	public static function object(array $properties = [], array $required = [], bool $additional = false): array {
		$schema = ['type' => 'object', 'properties' => (object)$properties];
		if ($required !== []) {
			$schema['required'] = $required;
		}
		if (!$additional) {
			$schema['additionalProperties'] = false;
		}
		return $schema;
	}

	/**
	 * Schema with the optional companyId every company tool takes.
	 *
	 * @param array<string, array<string, mixed>> $properties
	 * @param list<string> $required
	 * @return array<string, mixed>
	 */
	public static function company(array $properties = [], array $required = [], bool $additional = false): array {
		return self::object(['companyId' => self::companyId()] + $properties, $required, $additional);
	}

	/** @return array<string, mixed> */
	public static function companyId(): array {
		return self::int('ID of the company (see list_companies). May be left out when the user belongs to exactly one company.');
	}

	/** @return array<string, mixed> */
	public static function int(string $description): array {
		return ['type' => 'integer', 'description' => $description];
	}

	/**
	 * @param list<string>|null $enum
	 * @return array<string, mixed>
	 */
	public static function string(string $description, ?array $enum = null): array {
		$schema = ['type' => 'string', 'description' => $description];
		if ($enum !== null) {
			$schema['enum'] = $enum;
		}
		return $schema;
	}

	/** @return array<string, mixed> */
	public static function date(string $description): array {
		return ['type' => 'string', 'format' => 'date', 'description' => $description . ' (YYYY-MM-DD)'];
	}

	/** Decimal amount; strings keep the exact value. */
	public static function decimal(string $description): array {
		return ['type' => ['string', 'number'], 'description' => $description . ' Decimal, preferably as string, e.g. "12.50".'];
	}

	/** @return array<string, mixed> */
	public static function bool(string $description): array {
		return ['type' => 'boolean', 'description' => $description];
	}

	/**
	 * @param array<string, mixed> $items
	 * @return array<string, mixed>
	 */
	public static function array(array $items, string $description): array {
		return ['type' => 'array', 'items' => $items, 'description' => $description];
	}
}
