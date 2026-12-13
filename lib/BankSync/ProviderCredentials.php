<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

/** Access data of the company's own application at the provider. */
final class ProviderCredentials {
	public function __construct(
		public readonly string $applicationId,
		/** PEM, decrypted only for the request */
		#[\SensitiveParameter]
		public readonly string $privateKey,
	) {
	}
}
