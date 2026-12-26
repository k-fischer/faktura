<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Inbox;

/** Server for one connection in a process of its own, for answers that take time. */
final class TestServer {
	public readonly int $port;
	/** @var resource */
	private $process;

	/** @param string $code PHP code that talks to the client $c */
	public function __construct(string $code) {
		$start = 'error_reporting(0); $s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s, 10); ';
		$process = proc_open([PHP_BINARY, '-r', $start . $code], [1 => ['pipe', 'w']], $pipes);
		if ($process === false) {
			throw new \RuntimeException('No server');
		}
		$this->process = $process;
		$this->port = (int)substr((string)strrchr(trim((string)fgets($pipes[1])), ':'), 1);
	}

	public function __destruct() {
		proc_terminate($this->process);
	}
}
