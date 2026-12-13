<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

use RuntimeException;

/**
 * A request to the bank data provider failed. The kind tells the user
 * interface what to suggest:
 *
 * - credentials: application id or private key are wrong (or the
 *   application is not active)
 * - expired:     the bank consent expired or was revoked; connect again
 * - rate_limit:  the provider or the bank refused because of too many requests
 * - redirect:    the redirect URL is not registered for the application
 * - bank:        the bank answered with an error
 * - connect:     the provider could not be reached
 * - internal:    anything else
 */
final class BankSyncException extends RuntimeException {
	public const KINDS = ['credentials', 'expired', 'rate_limit', 'redirect', 'bank', 'connect', 'internal'];

	public function __construct(
		string $message,
		public readonly string $kind = 'internal',
		/** error code of the provider, e.g. EXPIRED_SESSION */
		public readonly ?string $providerCode = null,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}
}
