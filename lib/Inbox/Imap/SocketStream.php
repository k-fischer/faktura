<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Imap;

use OCP\Security\IRemoteHostValidator;

/** TCP connection with optional TLS, via PHP streams (no ext-imap needed). */
final class SocketStream implements ImapStream {
	/**
	 * Limits of one answer, so that a server cannot fill up the memory or keep
	 * a background job busy for hours: all of it (mails have up to 100 MB),
	 * its lines without mails, and the time (a minute, plus the size at a
	 * slow 20 KB/s).
	 */
	private const MAX_BYTES = 110 * 1024 * 1024;
	private const MAX_LINES = 8 * 1024 * 1024;
	private const SECONDS = 60;
	private const BYTES_PER_SECOND = 20000;
	/** Of the whole connection: more than MailboxImporter::MAX_SECONDS, less than InboxService::STALE_AFTER */
	private const CONNECTION_SECONDS = 1500;

	private string $buffer = '';
	private int $pos = 0;
	private float $opened;
	private float $asked;
	private int $received = 0;
	private int $lines = 0;

	/** @param resource $socket */
	private function __construct(
		private $socket,
		private bool $verifyCertificate,
		private string $host,
		private int $seconds,
		private int $connectionSeconds,
	) {
		$this->opened = $this->asked = microtime(true);
	}

	/**
	 * Addresses to connect to for a host. IRemoteHostValidator refuses local
	 * servers (unless 'allow_local_remote_servers' is set), but does not look
	 * names up: a public name may lead to an address in the local network.
	 *
	 * @param ?callable(string): list<string> $lookup for tests
	 * @return list<string> empty: not found, but local servers are allowed anyway
	 * @throws ImapException
	 */
	public static function addresses(IRemoteHostValidator $hosts, string $host, ?callable $lookup = null): array {
		$local = !$hosts->isValid($host);
		$addresses = $local ? [] : ($lookup ?? self::lookup(...))($host);
		foreach ($addresses as $address) {
			$local = $local || !$hosts->isValid($address);
		}
		if ($local) {
			throw new ImapException(sprintf('The server "%s" is in a local network; the Nextcloud admin has to allow local servers first.', $host), ImapException::CONNECT);
		}
		if ($addresses === [] && !$hosts->isValid('localhost')) {
			throw new ImapException(sprintf('The server "%s" was not found.', $host), ImapException::CONNECT);
		}
		return $addresses;
	}

	/** @return list<string> */
	private static function lookup(string $host): array {
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			return [$host];
		}
		$v6 = @dns_get_record(rtrim($host, '.') . '.', DNS_AAAA) ?: [];
		return [...(gethostbynamel($host) ?: []), ...array_column($v6, 'ipv6')];
	}

	/**
	 * @param 'ssl'|'starttls'|'none' $security
	 * @param list<string> $addresses checked addresses of the host, tried in
	 *                                turn; the certificate is still checked against the host
	 */
	public static function open(string $host, int $port, string $security, bool $verifyCertificate, int $timeout = 20, array $addresses = [], int $seconds = self::SECONDS, int $connectionSeconds = self::CONNECTION_SECONDS): self {
		$context = stream_context_create(['ssl' => self::tlsOptions($host, $verifyCertificate)]);
		$scheme = $security === 'ssl' ? 'tls' : 'tcp';
		$errno = 0;
		$error = '';
		$socket = false;
		$tls = false;
		$until = microtime(true) + $timeout;
		foreach ($addresses ?: [$host] as $address) {
			$socket = @stream_socket_client(
				sprintf('%s://%s:%d', $scheme, str_contains($address, ':') ? '[' . $address . ']' : $address, $port),
				$errno, $error, max(1, $until - microtime(true)), STREAM_CLIENT_CONNECT, $context,
			);
			// Reached, but not trusted: another address would only hide that
			$tls = $security === 'ssl' && ($error === '' || stripos($error, 'ssl') !== false || stripos($error, 'certificate') !== false);
			if ($socket !== false || $tls || microtime(true) >= $until) {
				break;
			}
		}
		if ($socket === false) {
			throw new ImapException(
				sprintf('Cannot connect to %s:%d: %s', $host, $port, $error !== '' ? $error : 'TLS handshake failed'),
				$tls ? ImapException::TLS : ImapException::CONNECT,
			);
		}
		stream_set_timeout($socket, $timeout);
		return new self($socket, $verifyCertificate, $host, $seconds, $connectionSeconds);
	}

	public function write(#[\SensitiveParameter] string $data): void {
		while ($data !== '') {
			$this->checkTime($this->connectionSeconds, $this->opened);
			$written = @fwrite($this->socket, $data);
			if ($written === false || $written === 0) {
				throw new ImapException('Connection closed while sending', ImapException::CONNECT);
			}
			$data = substr($data, $written);
		}
		$this->asked = microtime(true);
		$this->received = 0;
		$this->lines = 0;
	}

	public function readLine(): string {
		$from = $this->pos;
		while (($end = strpos($this->buffer, "\n", $from)) === false) {
			$this->buffer = $this->pos > 0 ? substr($this->buffer, $this->pos) : $this->buffer;
			$this->pos = 0;
			$from = strlen($this->buffer);
			$this->checkLines($from);
			$this->buffer .= $this->receive(65536);
		}
		$line = substr($this->buffer, $this->pos, $end + 1 - $this->pos);
		$this->pos = $end + 1;
		$this->lines += strlen($line);
		$this->checkLines(0);
		return $line;
	}

	private function checkLines(int $pending): void {
		if ($this->lines + $pending > self::MAX_LINES) {
			throw new ImapException('The answer of the server is too long', ImapException::CONNECT);
		}
	}

	public function read(int $length): string {
		$data = substr($this->buffer, $this->pos, $length);
		$this->pos += strlen($data);
		while (strlen($data) < $length) {
			$data .= $this->receive(min(65536, $length - strlen($data)));
		}
		return $data;
	}

	/** What has arrived, at most $length bytes. */
	private function receive(int $length): string {
		do {
			$this->checkTime($this->seconds + $this->received / self::BYTES_PER_SECOND, $this->asked);
			$this->checkTime($this->connectionSeconds, $this->opened);
			$chunk = fread($this->socket, $length);
			if ($chunk === false || ($chunk === '' && (feof($this->socket) || $this->timedOut()))) {
				throw new ImapException($this->timedOut() ? 'Server did not answer in time' : 'Connection closed by the server', ImapException::CONNECT);
			}
		} while ($chunk === '');
		$this->received += strlen($chunk);
		if ($this->received > self::MAX_BYTES) {
			throw new ImapException('The answer of the server is too long', ImapException::CONNECT);
		}
		return $chunk;
	}

	private function checkTime(float $seconds, float $since): void {
		if (microtime(true) - $since > $seconds) {
			throw new ImapException('Server did not answer in time', ImapException::CONNECT);
		}
	}

	public function startTls(): void {
		if ($this->pos < strlen($this->buffer)) {
			// Sent before TLS, but it would be read as if it came through TLS
			throw new ImapException('TLS handshake failed', ImapException::TLS);
		}
		foreach (self::tlsOptions($this->host, $this->verifyCertificate) as $key => $value) {
			stream_context_set_option($this->socket, 'ssl', $key, $value);
		}
		$ok = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
		if ($ok !== true) {
			throw new ImapException('TLS handshake failed', ImapException::TLS);
		}
	}

	public function close(): void {
		if (is_resource($this->socket)) {
			fclose($this->socket);
		}
	}

	private function timedOut(): bool {
		return (bool)(stream_get_meta_data($this->socket)['timed_out'] ?? false);
	}

	/** @return array<string, mixed> */
	private static function tlsOptions(string $host, bool $verify): array {
		return [
			'verify_peer' => $verify,
			'verify_peer_name' => $verify,
			'allow_self_signed' => !$verify,
			'peer_name' => $host,
			'SNI_enabled' => true,
		];
	}
}
