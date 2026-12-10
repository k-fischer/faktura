<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Mail;

use OCA\Faktura\Mail\MailTexts;
use OCA\Faktura\Tests\Unit\EInvoice\InvoiceFixtures;
use PHPUnit\Framework\TestCase;

final class MailTextsTest extends TestCase {
	public function testInvoice(): void {
		$texts = MailTexts::suggest(InvoiceFixtures::invoice());
		self::assertSame('Rechnung RE-2026-0001 von Muster IT e.U.', $texts['subject']);
		self::assertStringContainsString('unsere Rechnung RE-2026-0001 vom 09.12.2026 über 1.980,00 €.', $texts['body']);
		self::assertStringContainsString('bis 23.12.2026', $texts['body']);
		self::assertStringContainsString('ZUGFeRD', $texts['body']);
		self::assertStringEndsWith("Mit freundlichen Grüßen\nMuster IT e.U.", $texts['body']);
	}

	public function testCreditNoteIsNoGutschriftAndReferencesInvoice(): void {
		$texts = MailTexts::suggest(InvoiceFixtures::invoice('credit_note'));
		self::assertStringStartsWith('Rechnungskorrektur RK-2026-0001', $texts['subject']);
		self::assertStringContainsString('Rechnung RE-2026-0001', $texts['body']);
		self::assertStringNotContainsString('Gutschrift', $texts['subject'] . $texts['body']);
	}

	public function testXrechnungAndEnglish(): void {
		self::assertStringContainsString('XRechnung', MailTexts::suggest(InvoiceFixtures::invoice(), true)['body']);
		$en = MailTexts::suggest(InvoiceFixtures::invoice('invoice', ['language' => 'en']));
		self::assertSame('Invoice RE-2026-0001 from Muster IT e.U.', $en['subject']);
		self::assertStringContainsString('€ 1,980.00', $en['body']);
	}

	public function testQuoteWithoutNumberYet(): void {
		$texts = MailTexts::suggest(InvoiceFixtures::invoice('quote', ['number' => '', 'dueDate' => null]));
		self::assertSame('Angebot von Muster IT e.U.', $texts['subject']);
		self::assertStringContainsString('unser Angebot vom 09.12.2026', $texts['body']);
		self::assertStringNotContainsString('ZUGFeRD', $texts['body']);
	}
}
