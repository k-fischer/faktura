<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

use OCA\Faktura\BankSync\EnableBanking\EnableBankingProvider;

/** The bank data providers Faktura can use. Only Enable Banking so far. */
class ProviderRegistry {
	/** @var array<string, BankSyncProvider> */
	private array $providers = [];

	public function __construct(EnableBankingProvider $enableBanking) {
		$this->add($enableBanking);
	}

	public function add(BankSyncProvider $provider): void {
		$this->providers[$provider->id()] = $provider;
	}

	public function has(string $id): bool {
		return isset($this->providers[$id]);
	}

	/** @throws BankSyncException */
	public function get(string $id): BankSyncProvider {
		return $this->providers[$id] ?? throw new BankSyncException('Unknown bank data provider ' . $id);
	}

	/** @return list<string> */
	public function ids(): array {
		return array_keys($this->providers);
	}
}
