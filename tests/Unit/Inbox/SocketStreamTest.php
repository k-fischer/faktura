<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Inbox;

use OCA\Faktura\Inbox\Imap\ImapClient;
use OCA\Faktura\Inbox\Imap\ImapException;
use OCA\Faktura\Inbox\Imap\SocketStream;
use OCA\Faktura\Inbox\ImapConnector;
use OCA\Faktura\Inbox\MailboxImporter;
use OCA\Faktura\Mail\CompanyMailer;
use OCA\Faktura\Mail\Smtp\SmtpClient;
use OCA\Faktura\Mail\Smtp\SmtpException;
use OCA\Faktura\Service\InboxService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SocketStreamTest extends TestCase {
	public function testPublicNameOfALocalAddressIsRefused(): void {
		$lookup = static fn (): array => ['203.0.113.5', '10.0.0.5'];
		self::assertSame($lookup(), SocketStream::addresses($this->validator(true), 'mail.example.org', $lookup));
		$this->expectException(ImapException::class);
		// The browser translates this text by its pattern (src/serverMessages.spec.js)
		$this->expectExceptionMessage('The server "mail.example.org" is in a local network; the Nextcloud admin has to allow local servers first.');
		SocketStream::addresses($this->validator(false), 'mail.example.org', $lookup);
	}

	/** Connecting by name after all would look it up again, now perhaps with a local address. */
	public function testUnknownNameIsRefusedUnlessLocalServersAreAllowed(): void {
		$lookup = static fn (): array => [];
		self::assertSame([], SocketStream::addresses($this->validator(true), 'mail.example.org', $lookup));
		$this->expectException(ImapException::class);
		$this->expectExceptionMessage('The server "mail.example.org" was not found.');
		SocketStream::addresses($this->validator(false), 'mail.example.org', $lookup);
	}

	public function testAddressNeedsNoLookup(): void {
		self::assertSame(['203.0.113.5'], SocketStream::addresses($this->validator(false), '203.0.113.5'));
	}

	public function testConnectsToTheCheckedAddress(): void {
		$server = stream_socket_server('tcp://127.0.0.1:0');
		$port = (int)substr((string)strrchr((string)stream_socket_get_name($server, false), ':'), 1);
		// The name does not exist; the first address refuses the connection
		$stream = SocketStream::open('mail.invalid', $port, 'none', true, 5, ['127.0.0.2', '127.0.0.1']);
		$client = stream_socket_accept($server, 5);
		self::assertIsResource($client);
		fwrite($client, "* OK ready\r\n");
		self::assertStringContainsString('ready', $stream->readLine());
		$stream->close();
	}

	/** Otherwise the user would read "Connection refused" instead of the hint about the certificate. */
	public function testTlsErrorIsNotHiddenByTheNextAddress(): void {
		$server = new TestServer('fwrite($c, "no TLS\r\n"); fgets($c);');
		$this->expectExceptionCode(ImapException::TLS);
		SocketStream::open('mail.invalid', $server->port, 'ssl', true, 5, ['127.0.0.1', '127.0.0.2']);
	}

	/** @return array<string, array{string, bool}> */
	public static function clients(): array {
		return [
			'IMAP' => ['fwrite($c, "* OK hi\r\n"); fgets($c); fwrite($c, "F1 OK [CAPABILITY X]\r\n"); fgets($c);', false],
			'SMTP' => ['fwrite($c, "220 hi\r\n"); fgets($c); fwrite($c, "250-hi\r\n250 AUTH PLAIN\r\n"); fgets($c); fwrite($c, "235 ok\r\n"); fgets($c);', true],
		];
	}

	#[DataProvider('clients')]
	public function testClientsConnectToTheCheckedAddress(string $server, bool $smtp): void {
		$server = new TestServer($server);
		$this->expectNotToPerformAssertions();
		// The name does not exist, only the address leads to the server
		$smtp
			? SmtpClient::connect('mail.invalid', $server->port, 'none', true, 'u', 'p', addresses: ['127.0.0.1'])
			: ImapClient::connect('mail.invalid', $server->port, 'none', true, 'u', 'p', addresses: ['127.0.0.1']);
	}

	public function testServicesPassTheCheckedAddressOn(): void {
		$used = [];
		$connect = static function (string $host, int $port, string $security, bool $verify, string $user, string $password, string $name = '', array $addresses = []) use (&$used): never {
			$used[] = $addresses;
			throw new SmtpException('stop', SmtpException::CONNECT);
		};
		$settings = ['host' => '203.0.113.5', 'port' => 1, 'security' => 'ssl', 'verifyCertificate' => true, 'username' => 'u', 'fromAddress' => 'a@example.org', 'fromName' => 'A',
			'saveSent' => true, 'imapHost' => '203.0.113.6', 'imapPort' => 1, 'imapSecurity' => 'ssl'];
		$mailer = new CompanyMailer($this->validator(false), $this->createMock(ITimeFactory::class), $this->createMock(IConfig::class));
		$mailer->smtpFactory = $mailer->imapFactory = $connect;
		$connector = new ImapConnector($this->validator(false));
		$connector->factory = $connect;
		$imap = new \ReflectionMethod($mailer, 'imap');
		foreach ([fn () => $mailer->check($settings, 'p'), fn () => $imap->invoke($mailer, $settings, 'p'), fn () => $connector->connect($settings, 'p')] as $call) {
			try {
				$call();
			} catch (SmtpException) {
			}
		}
		self::assertSame([['203.0.113.5'], ['203.0.113.6'], ['203.0.113.5']], $used);
	}

	/** @return array{0: SocketStream, 1: resource} connection and its server side */
	private function pair(int $seconds): array {
		$server = stream_socket_server('tcp://127.0.0.1:0');
		$port = (int)substr((string)strrchr((string)stream_socket_get_name($server, false), ':'), 1);
		$stream = SocketStream::open('127.0.0.1', $port, 'none', true, 2, [], $seconds);
		$client = stream_socket_accept($server, 5);
		self::assertIsResource($client);
		return [$stream, $client];
	}

	public function testReadsLinesAndLiterals(): void {
		[$stream, $server] = $this->pair(5);
		fwrite($server, "* 1 {5}\r\na\nb\nc)\r\nF1 OK\r\n");
		self::assertSame("* 1 {5}\r\n", $stream->readLine());
		self::assertSame("a\nb\nc", $stream->read(5));
		self::assertSame(")\r\n", $stream->readLine());
		fwrite($server, 'half ');
		fclose($server);
		self::assertSame("F1 OK\r\n", $stream->readLine());
		$this->expectExceptionMessage('Connection closed by the server');
		$stream->readLine();
	}

	/** A server that sends a little now and then never runs into the timeout of a single read. */
	public function testAnswerHasATimeLimit(): void {
		$server = new TestServer('for ($i = 0; $i < 20; $i++) { fwrite($c, "x"); usleep(100000); } fwrite($c, "\r\n"); fgets($c);');
		$stream = SocketStream::open('127.0.0.1', $server->port, 'none', true, 5, [], 1);
		try {
			$stream->readLine();
			self::fail('No limit');
		} catch (ImapException $e) {
			self::assertSame('Server did not answer in time', $e->getMessage());
			self::assertSame(ImapException::CONNECT, $e->getCode());
		}
		usleep(500000);
		// Each command has its own
		$stream->write("F2 NOOP\r\n");
		self::assertStringEndsWith("x\r\n", $stream->readLine());
		$stream->close();
	}

	/** Every answer comes in time, but the server never lets go. */
	public function testConnectionHasATimeLimit(): void {
		$server = new TestServer('while (fgets($c) !== false) { fwrite($c, "ok\r\n"); }');
		$stream = SocketStream::open('127.0.0.1', $server->port, 'none', true, 5, [], 5, 1);
		$this->expectExceptionMessage('Server did not answer in time');
		for ($i = 0; $i < 200; $i++) {
			$stream->write("NOOP\r\n");
			self::assertSame("ok\r\n", $stream->readLine());
			usleep(10000);
		}
	}

	public function testConnectionTimeLimitAlsoCountsWithinAnAnswer(): void {
		$server = new TestServer('for ($i = 0; $i < 20; $i++) { fwrite($c, "x"); usleep(100000); } fwrite($c, "\r\n"); fgets($c);');
		$stream = SocketStream::open('127.0.0.1', $server->port, 'none', true, 5, [], 5, 1);
		$this->expectExceptionMessage('Server did not answer in time');
		$stream->readLine();
	}

	/** Ends before InboxService::STALE_AFTER, when another check of the mailbox may start. */
	public function testLimitsFitTogether(): void {
		$limit = static fn (string $class, string $name): int => (int)(new \ReflectionClassConstant($class, $name))->getValue();
		$connection = $limit(SocketStream::class, 'CONNECTION_SECONDS');
		self::assertGreaterThan($limit(MailboxImporter::class, 'MAX_SECONDS') + 300, $connection);
		self::assertLessThan($limit(InboxService::class, 'STALE_AFTER') - 120, $connection);
	}

	public function testEndlessAnswerIsRefused(): void {
		$server = new TestServer('$x = str_repeat("x", 1048576); while (fwrite($c, $x)) {}');
		$stream = SocketStream::open('127.0.0.1', $server->port, 'none', true, 5);
		$bytes = 0;
		try {
			while ($bytes < 150 * 1048576) {
				$bytes += strlen($stream->read(1048576));
			}
			self::fail('No limit');
		} catch (ImapException $e) {
			self::assertSame('The answer of the server is too long', $e->getMessage());
		}
		self::assertGreaterThan(100 * 1048576, $bytes, 'mails have up to 100 MB');
	}

	public function testEndlessLinesAreRefused(): void {
		[$stream, $server] = $this->pair(30);
		stream_set_blocking($server, false);
		$line = '* ' . str_repeat('x', 60000) . "\r\n";
		$bytes = 0;
		$this->expectExceptionMessage('too long');
		while ($bytes < 9 * 1024 * 1024) {
			$rest = $line;
			while ($rest !== '') {
				$rest = substr($rest, (int)fwrite($server, $rest));
			}
			$bytes += strlen($stream->readLine());
		}
	}

	/** Text sent before TLS must not count as sent through TLS. */
	public function testNothingFromBeforeTlsIsKept(): void {
		[$stream, $server] = $this->pair(5);
		fwrite($server, "F1 OK\r\n* CAPABILITY X\r\n");
		usleep(100000);
		$stream->readLine();
		try {
			$stream->startTls();
			self::fail('Accepted');
		} catch (ImapException $e) {
			self::assertSame(ImapException::TLS, $e->getCode());
		}
		$stream->close();
		self::assertSame('', stream_get_contents($server), 'refused before the handshake');
	}

	private function validator(bool $localAllowed): IRemoteHostValidator {
		$validator = $this->createMock(IRemoteHostValidator::class);
		$validator->method('isValid')->willReturnCallback(static fn (string $host): bool => $localAllowed || ($host !== 'localhost' && !str_starts_with($host, '10.')));
		return $validator;
	}
}
