<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Inbox;

use OCA\Faktura\Inbox\Imap\ImapException;
use OCA\Faktura\Inbox\Imap\ImapStream;

/** Plays back a recorded server transcript and records what the client sent. */
final class FakeStream implements ImapStream {
	public string $sent = '';
	public bool $tls = false;
	public bool $closed = false;
	public ?\Closure $onRead = null;
	private int $pos = 0;

	public function __construct(
		private string $server,
	) {
	}

	public function write(string $data): void {
		$this->sent .= $data;
	}

	public function readLine(): string {
		$end = strpos($this->server, "\n", $this->pos);
		if ($end === false) {
			throw new ImapException('end of transcript', ImapException::CONNECT);
		}
		$line = substr($this->server, $this->pos, $end - $this->pos + 1);
		$this->pos = $end + 1;
		return $line;
	}

	public function read(int $length): string {
		if ($this->onRead !== null) {
			($this->onRead)();
		}
		$data = substr($this->server, $this->pos, $length);
		$this->pos += $length;
		return $data;
	}

	public function startTls(): void {
		$this->tls = true;
	}

	public function close(): void {
		$this->closed = true;
	}
}
