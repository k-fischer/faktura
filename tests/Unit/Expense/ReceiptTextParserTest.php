<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

use OCA\Faktura\Expense\ReceiptTextParser;
use PHPUnit\Framework\TestCase;

final class ReceiptTextParserTest extends TestCase {
	private const AT_RATES = ['20', '13', '10', '0'];

	public function testAustrianReceipt(): void {
		$text = <<<TXT
			Elektro Huber GmbH
			Mariahilfer Straße 12, 1060 Wien
			UID: ATU 87654321
			Rechnung Nr.: 2026/0815
			Datum: 03.11.2026
			Kunde: Muster IT e.U., ATU12345678

			USB-C Kabel          2 x 9,90     19,80
			Monitor 27"                     1.249,00
			Nettobetrag                     1.057,33
			USt 20 %                          211,47
			Gesamtbetrag EUR                1.268,80
			TXT;
		$r = (new ReceiptTextParser())->parse($text, self::AT_RATES, 'ATU12345678');
		$this->assertNotNull($r);
		$this->assertSame('Elektro Huber GmbH', $r['supplierName']);
		$this->assertSame('ATU87654321', $r['supplierVatId']);
		$this->assertSame('AT', $r['supplierCountry']);
		$this->assertSame('2026/0815', $r['invoiceNumber']);
		$this->assertSame('2026-11-03', $r['issueDate']);
		$this->assertSame('1268.80', $r['total']);
		$this->assertTrue($r['amountsAreGross']);
		$this->assertSame([['amount' => '1268.80', 'vatRate' => '20', 'category' => 'other', 'description' => '']], $r['lines']);
		$this->assertSame(['guessed'], $r['warnings']);
	}

	public function testGermanTillReceiptWithTwoRates(): void {
		$text = "Bäckerei Krume\nKassenbon 4711\n12.11.26 08:14\nBrötchen 7%   3,20\nKaffee 19%   2,80\nSUMME\n6,00\nMwSt 7% 0,21 19% 0,45\nDE 811 234 567";
		$r = (new ReceiptTextParser())->parse($text, ['19', '7', '0'], null);
		$this->assertNotNull($r);
		$this->assertSame('6.00', $r['total']);
		$this->assertSame('2026-11-12', $r['issueDate']);
		$this->assertSame('DE811234567', $r['supplierVatId']);
		$this->assertContains('several_rates', $r['warnings']);
	}

	public function testOwnVatIdIsSkippedAndNothingFound(): void {
		$parser = new ReceiptTextParser();
		$this->assertNull($parser->parse('', self::AT_RATES, null));
		$this->assertNull($parser->parse("Hello\nworld", self::AT_RATES, null));
		$r = $parser->parse("Muster IT e.U.\nATU12345678\nSumme 10,00", self::AT_RATES, 'ATU 12345678');
		$this->assertNotNull($r);
		$this->assertNull($r['supplierVatId']);
		$this->assertSame('10.00', $r['total']);
		$this->assertSame('0', $r['lines'][0]['vatRate']);
	}
}
