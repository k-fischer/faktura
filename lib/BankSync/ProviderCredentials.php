<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

/** Access data of the company's own application at the provider. */
final class ProviderCredentials {
	public function __construct(
		public readonly string $applicationId,
		#[\SensitiveParameter]
		private readonly string $privateKey,
	) {
	}

	/** PEM, decrypted only for the request. Not a public property: Nextcloud logs those together with an exception. */
	public function privateKey(): string {
		return $this->privateKey;
	}
}
