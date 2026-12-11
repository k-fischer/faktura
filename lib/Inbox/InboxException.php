<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox;

/** A source cannot be checked; $kind tells the UI which hint to show. */
class InboxException extends \RuntimeException {
	public function __construct(
		string $message,
		public readonly string $kind,
	) {
		parent::__construct($message);
	}
}
