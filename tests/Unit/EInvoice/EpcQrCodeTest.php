<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use OCA\Faktura\EInvoice\EpcQrCode;
use OCA\Faktura\EInvoice\PdfTexts;
use OCA\Faktura\Money\Money;
use PHPUnit\Framework\TestCase;

final class EpcQrCodeTest extends TestCase {
	public function testPayload(): void {
		$this->assertSame(
			"BCD\n002\n1\nSCT\nBKAUATWW\nMuster IT e.U.\nAT611904300234573201\nEUR1980.00\n\n\nRE-2026-0001",
			EpcQrCode::payload('Muster  IT e.U.', 'AT61 1904 3002 3457 3201', 'bkauatww', Money::of('1980.00'), 'RE-2026-0001'),
		);
	}

	public function testInvalidBicIsLeftOut(): void {
		$payload = EpcQrCode::payload('A', 'AT611904300234573201', 'nope', Money::of('1.00'), 'X');
		$this->assertSame('', explode("\n", (string)$payload)[4]);
	}

	public function testLongNameIsCut(): void {
		$payload = EpcQrCode::payload(str_repeat('ä', 80), 'AT611904300234573201', null, Money::of('1.00'), 'X');
		$this->assertSame(70, mb_strlen(explode("\n", (string)$payload)[5]));
	}

	public function testUnencodableTransfers(): void {
		$this->assertNull(EpcQrCode::payload('A', 'AT611904300234573201', null, Money::of('1.00', 'CHF'), 'X'));
		$this->assertNull(EpcQrCode::payload('A', 'AT611904300234573201', null, Money::of('0.00'), 'X'));
		$this->assertNull(EpcQrCode::payload('A', 'AT611904300234573201', null, Money::of('-5.00'), 'X'));
		$this->assertNull(EpcQrCode::payload('A', 'kein IBAN', null, Money::of('5.00'), 'X'));
		$this->assertNull(EpcQrCode::payload(' ', 'AT611904300234573201', null, Money::of('5.00'), 'X'));
	}

	public function testPngDataUri(): void {
		$png = EpcQrCode::png("BCD\n002\n1\nSCT\n\nA\nAT611904300234573201\nEUR1.00\n\n\nX");
		$this->assertNotNull($png);
		$this->assertStringStartsWith('data:image/png;base64,', $png);
		$this->assertSame($png, EpcQrCode::png("BCD\n002\n1\nSCT\n\nA\nAT611904300234573201\nEUR1.00\n\n\nX"));
	}

	public function testSingularUnitForQuantityOne(): void {
		$this->assertSame('Monat', PdfTexts::unit('MON', 'de', '1'));
		$this->assertSame('Monate', PdfTexts::unit('MON', 'de', '2'));
		$this->assertSame('Monate', PdfTexts::unit('MON', 'de'));
		$this->assertSame('Std.', PdfTexts::unit('HUR', 'de', '1'));
		$this->assertSame('m²', PdfTexts::unit('MTK', 'de', '1'));
		$this->assertSame('m²', PdfTexts::unit('MTK', 'en', '1'));
		$this->assertSame('month', PdfTexts::unit('MON', 'en', '1.000000'));
	}
}
