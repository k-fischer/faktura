<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Exception;

use RuntimeException;

/**
 * The PDF or e-invoice could not be produced. The message is meant for the
 * user; the reason code is stable for the frontend.
 */
final class EInvoiceException extends RuntimeException {
	public function __construct(
		public readonly string $reason,
		string $message,
		/** @var list<string> machine-readable missing fields, e.g. "seller.street" */
		public readonly array $fields = [],
	) {
		parent::__construct($message);
	}
}
