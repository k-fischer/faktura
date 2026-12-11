<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Imap;

/** Byte stream to an IMAP server; a fake one in tests. */
interface ImapStream {
	public function write(string $data): void;

	/** One line including its CRLF. @throws ImapException at the end of the stream */
	public function readLine(): string;

	/** Exactly $length bytes. @throws ImapException at the end of the stream */
	public function read(int $length): string;

	/** Switches the connection to TLS (after STARTTLS). */
	public function startTls(): void;

	public function close(): void;
}
