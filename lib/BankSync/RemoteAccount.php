<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

/** An account the user gave access to, as the provider reports it. */
final class RemoteAccount {
	public function __construct(
		/** id of the account within the provider session */
		public readonly string $uid,
		public readonly ?string $iban,
		public readonly string $name = '',
		public readonly ?string $currency = null,
	) {
	}
}
