<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mail\Smtp;

use OCA\Faktura\Inbox\Imap\ImapException;
use OCA\Faktura\Inbox\Imap\ImapStream;
use OCA\Faktura\Inbox\Imap\SocketStream;

/**
 * Small SMTP client (RFC 5321) for the company's own sender account:
 * EHLO, STARTTLS, AUTH PLAIN/LOGIN, one message per connection. It shares
 * the TLS socket code with the IMAP client of the receipt inbox.
 */
final class SmtpClient {
	/** @var array<string, string> EHLO keywords => parameters */
	private array $extensions = [];

	public function __construct(
		private ImapStream $stream,
		private string $localName = 'localhost',
	) {
	}

	/**
	 * Connects, says hello, switches to TLS and logs in.
	 *
	 * @param 'ssl'|'starttls'|'none' $security
	 * @param list<string> $addresses see SocketStream::addresses()
	 */
	public static function connect(string $host, int $port, string $security, bool $verifyCertificate, string $user, #[\SensitiveParameter] string $password, string $localName = 'localhost', int $timeout = 20, array $addresses = []): self {
		try {
			$stream = SocketStream::open($host, $port, $security, $verifyCertificate, $timeout, $addresses);
		} catch (ImapException $e) {
			throw new SmtpException($e->getMessage(), $e->getCode() === ImapException::TLS ? SmtpException::TLS : SmtpException::CONNECT, $e);
		}
		$client = new self($stream, $localName);
		try {
			$client->greeting();
			$client->ehlo();
			if ($security === 'starttls') {
				$client->startTls();
			}
			if ($user !== '') {
				$client->login($user, $password);
			}
		} catch (SmtpException $e) {
			$stream->close();
			throw $e;
		}
		return $client;
	}

	public function greeting(): void {
		[$code, $text] = $this->reply();
		if ($code !== 220) {
			throw new SmtpException('Not an SMTP server or not ready: ' . $text, SmtpException::CONNECT);
		}
	}

	public function ehlo(): void {
		[$code, $text, $lines] = $this->command('EHLO ' . $this->localName);
		if ($code !== 250) {
			throw new SmtpException('EHLO refused: ' . $text, SmtpException::PROTOCOL);
		}
		$this->extensions = [];
		foreach (array_slice($lines, 1) as $line) {
			$parts = explode(' ', trim($line), 2);
			$this->extensions[strtoupper($parts[0])] = strtoupper($parts[1] ?? '');
		}
	}

	public function startTls(): void {
		if (!isset($this->extensions['STARTTLS'])) {
			throw new SmtpException('The server does not offer STARTTLS', SmtpException::TLS);
		}
		$this->expect('STARTTLS', 220, SmtpException::TLS);
		try {
			$this->stream->startTls();
		} catch (ImapException $e) {
			throw new SmtpException($e->getMessage(), SmtpException::TLS, $e);
		}
		// What the server said before TLS must not be trusted (RFC 3207)
		$this->ehlo();
	}

	public function login(string $user, #[\SensitiveParameter] string $password): void {
		$methods = explode(' ', $this->extensions['AUTH'] ?? '');
		if (in_array('PLAIN', $methods, true)) {
			$this->expect('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $password), 235, SmtpException::LOGIN, 'AUTH PLAIN ***');
		} elseif (in_array('LOGIN', $methods, true)) {
			$this->expect('AUTH LOGIN', 334, SmtpException::LOGIN);
			$this->expect(base64_encode($user), 334, SmtpException::LOGIN, '***');
			$this->expect(base64_encode($password), 235, SmtpException::LOGIN, '***');
		} else {
			throw new SmtpException('The server offers no supported login method (PLAIN or LOGIN); is TLS switched on?', SmtpException::LOGIN);
		}
	}

	/**
	 * Sends one message. Recipients the server refuses are returned; when it
	 * refuses all of them, nothing is sent.
	 *
	 * @param list<string> $recipients To, Cc and Bcc
	 * @return list<string> refused recipients
	 */
	public function send(string $from, array $recipients, string $message): array {
		$this->expect('MAIL FROM:<' . $from . '>', 250, SmtpException::REJECTED);
		$refused = [];
		foreach ($recipients as $rcpt) {
			[$code] = $this->command('RCPT TO:<' . $rcpt . '>');
			if ($code !== 250 && $code !== 251) {
				$refused[] = $rcpt;
			}
		}
		if (count($refused) === count($recipients)) {
			$this->command('RSET');
			throw new SmtpException('The server refused all recipients: ' . implode(', ', $refused), SmtpException::REJECTED);
		}
		$this->expect('DATA', 354, SmtpException::PROTOCOL);
		// Dot-stuffing (RFC 5321 4.5.2), then the end marker
		$data = preg_replace('/^\./m', '..', $message) ?? $message;
		if (!str_ends_with($data, "\r\n")) {
			$data .= "\r\n";
		}
		$this->stream->write($data . ".\r\n");
		[$code, $text] = $this->reply();
		if ($code !== 250) {
			throw new SmtpException('The server did not accept the message: ' . $text, SmtpException::REJECTED);
		}
		return $refused;
	}

	public function quit(): void {
		try {
			$this->command('QUIT');
		} catch (SmtpException) {
			// The server may close before answering
		} finally {
			$this->stream->close();
		}
	}

	/** @return array{0: int, 1: string, 2: list<string>} */
	private function command(#[\SensitiveParameter] string $line): array {
		try {
			$this->stream->write($line . "\r\n");
		} catch (ImapException $e) {
			throw new SmtpException($e->getMessage(), SmtpException::CONNECT, $e);
		}
		return $this->reply();
	}

	private function expect(#[\SensitiveParameter] string $line, int $code, int $errorKind, ?string $logLine = null): void {
		[$got, $text] = $this->command($line);
		if ($got !== $code) {
			throw new SmtpException(sprintf('%s: %s', explode(' ', $logLine ?? $line)[0] . (str_starts_with($line, 'AUTH') ? ' (login)' : ''), $text), $errorKind);
		}
	}

	/**
	 * Reads a (multi-line) reply.
	 *
	 * @return array{0: int, 1: string, 2: list<string>} code, text of all lines, text of each line
	 */
	private function reply(): array {
		$lines = [];
		while (true) {
			try {
				$line = rtrim($this->stream->readLine(), "\r\n");
			} catch (ImapException $e) {
				throw new SmtpException($e->getMessage(), SmtpException::CONNECT, $e);
			}
			if (preg_match('/^(\d{3})([ -])(.*)$/', $line, $m) !== 1) {
				if (preg_match('/^(\d{3})$/', $line, $m) === 1) {
					$lines[] = '';
					return [(int)$m[1], $m[1], $lines];
				}
				throw new SmtpException('Unexpected answer: ' . mb_substr($line, 0, 200), SmtpException::PROTOCOL);
			}
			$lines[] = $m[3];
			if ($m[2] === ' ') {
				return [(int)$m[1], mb_substr($m[1] . ' ' . implode(' ', $lines), 0, 300), $lines];
			}
		}
	}
}
