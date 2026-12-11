<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Inbox;

use OCA\Faktura\Inbox\Mime\MailHeaders;
use OCA\Faktura\Inbox\Mime\MimeParser;
use PHPUnit\Framework\TestCase;

final class MimeParserTest extends TestCase {
	private const PDF = "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n";

	public function testAttachmentsOfNestedMultipartWithEncodedNames(): void {
		$pdf = chunk_split(base64_encode(self::PDF), 76, "\r\n");
		$raw = implode("\r\n", [
			'From: =?UTF-8?Q?M=C3=BCller_GmbH?= <rechnung@mueller.example>',
			'To: belege@me.example',
			'Subject: =?UTF-8?B?SWhyZSBSZWNobnVuZw==?= =?UTF-8?B?IE5yLiA0Mg==?=',
			'Message-ID: <abc@mueller.example>',
			'Date: Thu, 10 Dec 2026 09:15:00 +0100 (CET)',
			'MIME-Version: 1.0',
			'Content-Type: multipart/mixed; boundary="outer"',
			'',
			'preamble',
			'--outer',
			'Content-Type: multipart/alternative; boundary=inner',
			'',
			'--inner',
			'Content-Type: text/plain; charset=utf-8',
			'',
			'Hallo',
			'--inner',
			'Content-Type: text/html; charset=utf-8',
			'',
			'<p>Hallo</p>',
			'--inner--',
			'--outer',
			'Content-Type: application/octet-stream; name="ignored.pdf"',
			'Content-Disposition: attachment;',
			" filename*0*=utf-8''Rechnung%20M%C3%BC;",
			' filename*1=ller.pdf',
			'Content-Transfer-Encoding: base64',
			'',
			rtrim($pdf),
			'--outer',
			'Content-Type: image/png; name="=?ISO-8859-1?Q?Logo_f=FCr_Mail.png?="',
			'Content-Disposition: inline',
			'Content-Transfer-Encoding: base64',
			'',
			base64_encode("\x89PNG\r\n\x1a\n...."),
			'--outer--',
			'epilogue',
		]);
		$attachments = MimeParser::attachments($raw);
		self::assertCount(2, $attachments);
		self::assertSame('Rechnung Müller.pdf', $attachments[0]->name);
		self::assertSame(self::PDF, $attachments[0]->content);
		self::assertSame('pdf', $attachments[0]->kind());
		self::assertSame('Logo für Mail.png', $attachments[1]->name);
		self::assertSame('image', $attachments[1]->kind());
		self::assertSame('png', $attachments[1]->extension());

		$h = MailHeaders::fromRaw($raw);
		self::assertSame('Müller GmbH <rechnung@mueller.example>', $h->from);
		self::assertSame('rechnung@mueller.example', $h->fromAddress());
		self::assertSame('Ihre Rechnung Nr. 42', $h->subject);
		self::assertSame('<abc@mueller.example>', $h->messageId);
		self::assertSame('2026-12-10', $h->date?->format('Y-m-d'));
	}

	public function testForwardedMailAndQuotedPrintableAndSimpleFilenameStar(): void {
		$inner = implode("\r\n", [
			'Subject: Rechnung',
			'Content-Type: multipart/mixed; boundary=b2',
			'',
			'--b2',
			"Content-Type: application/pdf; name*=UTF-8''Gr%C3%BC%C3%9Fe.pdf",
			'Content-Transfer-Encoding: quoted-printable',
			'',
			'%PDF-1.4 =C3=A4',
			'--b2--',
		]);
		$raw = implode("\r\n", [
			'Subject: Fwd: Rechnung',
			'Content-Type: multipart/mixed; boundary=b1',
			'',
			'--b1',
			'Content-Type: text/plain',
			'',
			'siehe Anhang',
			'--b1',
			'Content-Type: message/rfc822',
			'Content-Disposition: attachment; filename="Rechnung.eml"',
			'',
			$inner,
			'--b1--',
		]);
		$attachments = MimeParser::attachments($raw);
		self::assertCount(1, $attachments);
		self::assertSame('Grüße.pdf', $attachments[0]->name);
		self::assertSame('%PDF-1.4 ä', $attachments[0]->content);
	}

	public function testSinglePartPdfAndXmlDetection(): void {
		$raw = "Content-Type: application/pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode(self::PDF);
		$attachments = MimeParser::attachments($raw);
		self::assertCount(1, $attachments);
		self::assertSame('', $attachments[0]->name);
		self::assertSame('pdf', $attachments[0]->kind());

		$xml = "Content-Type: multipart/mixed; boundary=x\n\n--x\nContent-Type: text/xml; name=a.xml\n\n<?xml version=\"1.0\"?><rsm:CrossIndustryInvoice xmlns:rsm=\"x\"/>\n--x\nContent-Type: text/xml; name=b.xml\n\n<?xml version=\"1.0\"?><foo/>\n--x--\n";
		$attachments = MimeParser::attachments($xml);
		self::assertSame(['xml', null], [$attachments[0]->kind(), $attachments[1]->kind()]);
	}
}
