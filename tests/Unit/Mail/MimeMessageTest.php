<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Mail;

use OCA\Faktura\Inbox\Mime\MailHeaders;
use OCA\Faktura\Inbox\Mime\MimeParser;
use OCA\Faktura\Mail\MimeMessage;
use PHPUnit\Framework\TestCase;

final class MimeMessageTest extends TestCase {
	public function testMessageWithAttachment(): void {
		$raw = MimeMessage::build(
			['address' => 'rechnung@firma.example', 'name' => 'Müller & Söhne GmbH'],
			['address' => 'office@firma.example', 'name' => 'Müller & Söhne GmbH'],
			['kunde@example.com'],
			['buchhaltung@example.com'],
			'Rechnung RE-2026-0001 von Müller & Söhne GmbH – Dezember',
			"Sehr geehrte Damen und Herren,\n\nanbei die Rechnung.\n.\nGrüße",
			[['name' => 'RE-2026-0001.pdf', 'content' => "%PDF-1.7\n\x00\xff", 'mime' => 'application/pdf']],
			1765450000,
			'BOUNDARY',
			'id@firma.example',
		);
		$this->assertStringContainsString("Date: Thu, 11 Dec 2025 10:46:40 +0000\r\n", $raw);
		$this->assertStringContainsString("Message-ID: <id@firma.example>\r\n", $raw);
		$this->assertStringContainsString("To: kunde@example.com\r\nCc: buchhaltung@example.com\r\n", $raw);
		$this->assertStringNotContainsString('Bcc', $raw);
		foreach (explode("\r\n", $raw) as $line) {
			$this->assertLessThanOrEqual(78, strlen($line), $line);
		}
		$this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $raw, 'only CRLF line ends');

		// Our own parser (receipt inbox) reads it back
		$headers = MailHeaders::fromRaw($raw);
		$this->assertSame('Rechnung RE-2026-0001 von Müller & Söhne GmbH – Dezember', $headers->subject);
		$this->assertSame('rechnung@firma.example', $headers->fromAddress());
		$attachments = MimeParser::attachments($raw);
		$this->assertCount(1, $attachments);
		$this->assertSame('RE-2026-0001.pdf', $attachments[0]->name);
		$this->assertSame("%PDF-1.7\n\x00\xff", $attachments[0]->content);
		$this->assertStringContainsString("anbei die Rechnung.\r\n.\r\nGr=C3=BC=C3=9Fe", $raw);
	}

	public function testNoHeaderInjection(): void {
		$raw = MimeMessage::build(['address' => 'a@example.org', 'name' => "Evil\r\nBcc: x@example.org"], null, ['b@example.org'], [], "Hi\r\nBcc: y@example.org", 'x', [], 0);
		$this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $raw);
	}

	public function testReplyToOnlyWhenDifferent(): void {
		$from = ['address' => 'office@firma.example', 'name' => 'Firma'];
		$this->assertStringNotContainsString('Reply-To', MimeMessage::build($from, $from, ['b@example.org'], [], 'S', 'x', [], 0));
	}
}
