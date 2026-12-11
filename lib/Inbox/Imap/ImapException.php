<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Imap;

/**
 * Connection, login or protocol error. The code says which, so the UI can
 * explain it: see the constants.
 */
class ImapException extends \RuntimeException {
	public const CONNECT = 1;
	public const TLS = 2;
	public const LOGIN = 3;
	public const MAILBOX = 4;
	public const PROTOCOL = 5;

	public function kind(): string {
		return match ($this->getCode()) {
			self::CONNECT => 'connect',
			self::TLS => 'tls',
			self::LOGIN => 'login',
			self::MAILBOX => 'mailbox',
			default => 'protocol',
		};
	}
}
