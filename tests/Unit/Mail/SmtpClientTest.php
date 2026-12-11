<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Mail;

use OCA\Faktura\Mail\Smtp\SmtpClient;
use OCA\Faktura\Mail\Smtp\SmtpException;
use OCA\Faktura\Tests\Unit\Inbox\FakeStream;
use PHPUnit\Framework\TestCase;

final class SmtpClientTest extends TestCase {
	private const EHLO = "250-mail.example.org Hello\r\n250-SIZE 52428800\r\n250-STARTTLS\r\n250-AUTH LOGIN PLAIN\r\n250 8BITMIME\r\n";

	public function testStartTlsLoginAndSend(): void {
		$stream = new FakeStream("220 mail.example.org ESMTP\r\n" . self::EHLO . "220 go ahead\r\n" . self::EHLO
			. "235 ok\r\n250 ok\r\n250 ok\r\n550 no such user\r\n354 go\r\n250 queued\r\n221 bye\r\n");
		$client = new SmtpClient($stream, 'cloud.example.org');
		$client->greeting();
		$client->ehlo();
		$client->startTls();
		$client->login('office@firma.example', 'geheim');
		$refused = $client->send('office@firma.example', ['kunde@example.com', 'weg@example.com'], "Subject: x\r\n\r\n.Punkt am Anfang\r\nText");
		$client->quit();

		$this->assertTrue($stream->tls);
		$this->assertTrue($stream->closed);
		$this->assertSame(['weg@example.com'], $refused);
		$this->assertStringContainsString("EHLO cloud.example.org\r\nSTARTTLS\r\nEHLO cloud.example.org\r\n", $stream->sent);
		$this->assertStringContainsString('AUTH PLAIN ' . base64_encode("\0office@firma.example\0geheim") . "\r\n", $stream->sent);
		$this->assertStringContainsString("MAIL FROM:<office@firma.example>\r\nRCPT TO:<kunde@example.com>\r\nRCPT TO:<weg@example.com>\r\nDATA\r\n", $stream->sent);
		// dot-stuffing and end marker
		$this->assertStringContainsString("\r\n..Punkt am Anfang\r\nText\r\n.\r\n", $stream->sent);
	}

	public function testLoginFallsBackToLogin(): void {
		$stream = new FakeStream("220 hi\r\n250-hi\r\n250 AUTH LOGIN\r\n334 VXNlcm5hbWU6\r\n334 UGFzc3dvcmQ6\r\n535 wrong\r\n");
		$client = new SmtpClient($stream);
		$client->greeting();
		$client->ehlo();
		try {
			$client->login('u', 'p');
			$this->fail('expected login error');
		} catch (SmtpException $e) {
			$this->assertSame('login', $e->kind());
			$this->assertStringNotContainsString(base64_encode('p'), $e->getMessage());
		}
	}

	public function testWithoutStartTlsOffer(): void {
		$client = new SmtpClient(new FakeStream("220 hi\r\n250 hi\r\n"));
		$client->greeting();
		$client->ehlo();
		$this->expectExceptionCode(SmtpException::TLS);
		$client->startTls();
	}

	public function testAllRecipientsRefused(): void {
		$client = new SmtpClient(new FakeStream("250 ok\r\n550 no\r\n250 reset\r\n"));
		$this->expectExceptionCode(SmtpException::REJECTED);
		$client->send('a@example.org', ['b@example.org'], 'x');
	}
}
