<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp;

use Closure;
use OCA\Faktura\Exception\ValidationException;

/**
 * Arguments of a tool call. Type errors are reported as ValidationException,
 * which the server returns as a tool error the model can correct.
 */
final class Args {
	/** @var array<string, mixed> */
	private array $values;

	/**
	 * @param array<string, mixed> $values
	 * @param Closure(): ?int $defaultCompany the user's only company, if exactly one
	 */
	public function __construct(
		array $values,
		private Closure $defaultCompany,
	) {
		$this->values = self::normaliseNumbers($values);
	}

	/** @return array<string, mixed> */
	public function all(): array {
		return $this->values;
	}

	public function has(string $name): bool {
		return array_key_exists($name, $this->values) && $this->values[$name] !== null;
	}

	/**
	 * Arguments without the given keys, as input array for a service.
	 *
	 * @param list<string> $except
	 * @return array<string, mixed>
	 */
	public function input(array $except = ['companyId', 'id']): array {
		return array_diff_key($this->values, array_flip($except));
	}

	public function companyId(): int {
		if ($this->has('companyId')) {
			return $this->int('companyId');
		}
		return ($this->defaultCompany)() ?? throw new ValidationException(['companyId' => 'Required: you belong to several companies (see list_companies)']);
	}

	public function int(string $name): int {
		return $this->optInt($name) ?? throw new ValidationException([$name => 'Required']);
	}

	public function optInt(string $name): ?int {
		if (!$this->has($name)) {
			return null;
		}
		$value = $this->values[$name];
		if (is_int($value)) {
			return $value;
		}
		if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
			return (int)$value;
		}
		throw new ValidationException([$name => 'Must be an integer']);
	}

	public function string(string $name): string {
		$value = $this->optString($name);
		if ($value === null || $value === '') {
			throw new ValidationException([$name => 'Required']);
		}
		return $value;
	}

	public function optString(string $name): ?string {
		if (!$this->has($name)) {
			return null;
		}
		$value = $this->values[$name];
		if (is_string($value) || is_int($value)) {
			return (string)$value;
		}
		throw new ValidationException([$name => 'Must be a string']);
	}

	/** @param list<string> $allowed */
	public function oneOf(string $name, array $allowed, ?string $default = null): string {
		$value = $this->optString($name) ?? $default;
		if ($value === null || !in_array($value, $allowed, true)) {
			throw new ValidationException([$name => 'One of: ' . implode(', ', $allowed)]);
		}
		return $value;
	}

	public function bool(string $name, bool $default = false): bool {
		if (!$this->has($name)) {
			return $default;
		}
		$value = $this->values[$name];
		if (is_bool($value)) {
			return $value;
		}
		$parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		return $parsed ?? throw new ValidationException([$name => 'Must be true or false']);
	}

	/** @return array<mixed> */
	public function array(string $name, bool $required = true): array {
		if (!$this->has($name)) {
			if ($required) {
				throw new ValidationException([$name => 'Required']);
			}
			return [];
		}
		if (!is_array($this->values[$name])) {
			throw new ValidationException([$name => 'Must be an array']);
		}
		return $this->values[$name];
	}

	/**
	 * The services take decimals as strings on purpose (no float rounding);
	 * models often send JSON numbers, so floats are turned into exact
	 * decimal strings here.
	 */
	private static function normaliseNumbers(mixed $value): mixed {
		if (is_float($value)) {
			$text = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
			return $text === '-0' ? '0' : $text;
		}
		if (is_array($value)) {
			return array_map(self::normaliseNumbers(...), $value);
		}
		return $value;
	}
}
