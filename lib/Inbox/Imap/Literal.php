<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Imap;

/** A string argument: sent quoted where possible, otherwise as a literal. */
final class Literal {
	public function __construct(
		public readonly string $value,
	) {
	}

	/** Quoted strings cannot hold 8-bit characters, CR or LF. */
	public function canQuote(): bool {
		return preg_match('/[^\x20-\x7E]/', $this->value) !== 1 && strlen($this->value) < 1000;
	}
}
