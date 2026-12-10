<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Country;

use InvalidArgumentException;

/**
 * Lookup of the available country modules by ISO code.
 */
final class CountryRegistry {
	/** @var array<string, CountryModule> */
	private array $modules = [];

	/** @param iterable<CountryModule> $modules */
	public function __construct(iterable $modules) {
		foreach ($modules as $module) {
			$this->modules[$module->getCode()] = $module;
		}
	}

	public function get(string $countryCode): CountryModule {
		$code = strtoupper($countryCode);
		if (!isset($this->modules[$code])) {
			throw new InvalidArgumentException('Unsupported country: ' . $countryCode);
		}
		return $this->modules[$code];
	}

	public function has(string $countryCode): bool {
		return isset($this->modules[strtoupper($countryCode)]);
	}

	/** @return list<string> */
	public function getCodes(): array {
		return array_keys($this->modules);
	}
}
