<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

/** Result of a completed bank authorization. */
final class ProviderSession {
	/**
	 * @param list<RemoteAccount> $accounts
	 */
	public function __construct(
		public readonly string $sessionId,
		/** unix time until which the consent is valid */
		public readonly ?int $validUntil,
		public readonly array $accounts,
	) {
	}
}
