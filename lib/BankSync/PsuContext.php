<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

/**
 * The user ("PSU", payment service user) is present: their IP address and
 * browser are forwarded to the bank. PSD2 lets banks limit requests made
 * without the user (background jobs) to a few per day; requests the user
 * triggers do not count against that limit.
 */
final class PsuContext {
	public function __construct(
		public readonly string $ipAddress,
		public readonly string $userAgent,
	) {
	}
}
