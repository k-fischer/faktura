<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Imap;

/** TCP connection with optional TLS, via PHP streams (no ext-imap needed). */
final class SocketStream implements ImapStream {
	/** @param resource $socket */
	private function __construct(
		private $socket,
		private bool $verifyCertificate,
		private string $host,
	) {
	}

	/** @param 'ssl'|'starttls'|'none' $security */
	public static function open(string $host, int $port, string $security, bool $verifyCertificate, int $timeout = 20): self {
		$context = stream_context_create(['ssl' => self::tlsOptions($host, $verifyCertificate)]);
		$scheme = $security === 'ssl' ? 'tls' : 'tcp';
		$errno = 0;
		$error = '';
		$socket = @stream_socket_client(
			sprintf('%s://%s:%d', $scheme, str_contains($host, ':') ? '[' . $host . ']' : $host, $port),
			$errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context,
		);
		if ($socket === false) {
			$tls = $security === 'ssl' && ($error === '' || stripos($error, 'ssl') !== false || stripos($error, 'certificate') !== false);
			throw new ImapException(
				sprintf('Cannot connect to %s:%d: %s', $host, $port, $error !== '' ? $error : 'TLS handshake failed'),
				$tls ? ImapException::TLS : ImapException::CONNECT,
			);
		}
		stream_set_timeout($socket, $timeout);
		return new self($socket, $verifyCertificate, $host);
	}

	public function write(string $data): void {
		while ($data !== '') {
			$written = @fwrite($this->socket, $data);
			if ($written === false || $written === 0) {
				throw new ImapException('Connection closed while sending', ImapException::CONNECT);
			}
			$data = substr($data, $written);
		}
	}

	public function readLine(): string {
		$line = fgets($this->socket);
		if ($line === false) {
			throw new ImapException($this->timedOut() ? 'Server did not answer in time' : 'Connection closed by the server', ImapException::CONNECT);
		}
		return $line;
	}

	public function read(int $length): string {
		$data = '';
		while (strlen($data) < $length) {
			$chunk = fread($this->socket, min(65536, $length - strlen($data)));
			if ($chunk === false || ($chunk === '' && feof($this->socket)) || ($chunk === '' && $this->timedOut())) {
				throw new ImapException('Connection closed while reading', ImapException::CONNECT);
			}
			$data .= $chunk;
		}
		return $data;
	}

	public function startTls(): void {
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
