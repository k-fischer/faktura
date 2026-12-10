<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Money;

use OCA\Faktura\Money\LineAmount;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\VatBreakdown;
use PHPUnit\Framework\TestCase;

final class VatBreakdownTest extends TestCase {
	public function testVatIsCalculatedOnGroupSumNotPerLine(): void {
		// 3 x 0.13 at 19 %:
		// per line 0.0247 -> 0.02, summed = 0.06 (wrong)
		// on the sum 0.39 -> 0.0741 -> 0.07 (EN 16931)
		$vat = new VatBreakdown();
		for ($i = 0; $i < 3; $i++) {
			$vat->addLine('S', '19', Money::of('0.13'));
		}
		$groups = $vat->getGroups();
		self::assertCount(1, $groups);
		self::assertSame(39, $groups[0]['base']->getMinor());
		self::assertSame(7, $groups[0]['tax']->getMinor());
		self::assertSame(46, $vat->getGrossTotal()->getMinor());
	}

	public function testGroupsByCategoryAndRate(): void {
		$vat = (new VatBreakdown())
			->addLine('S', '20', Money::of('100'))
			->addLine('S', '10', Money::of('50'))
			->addLine('S', '20.00', Money::of('10'))   // same rate, different notation
			->addLine('E', '0', Money::of('5'));

		$groups = $vat->getGroups();
		self::assertCount(3, $groups);
		self::assertSame('20', $groups[0]['rate']);
		self::assertSame(11000, $groups[0]['base']->getMinor());
		self::assertSame(2200, $groups[0]['tax']->getMinor());
		self::assertSame(500, $groups[1]['tax']->getMinor());
		self::assertSame(0, $groups[2]['tax']->getMinor());

		self::assertSame(16500, $vat->getNetTotal()->getMinor());
		self::assertSame(2700, $vat->getTaxTotal()->getMinor());
		self::assertSame(19200, $vat->getGrossTotal()->getMinor());
	}

	public function testCreditNoteMirrorsInvoice(): void {
		$invoice = (new VatBreakdown())->addLine('S', '19', Money::of('10.55'));
		$credit = (new VatBreakdown())->addLine('S', '19', Money::of('-10.55'));
		self::assertSame(-$invoice->getGrossTotal()->getMinor(), $credit->getGrossTotal()->getMinor());
	}

	public function testLineAmountWithHighPrecisionUnitPrice(): void {
		// 1,000 units at 0.0125 EUR = 12.50
		self::assertSame(1250, LineAmount::net('1000', '0.0125')->getMinor());
		// 3 h at 33.335 = 100.005 -> 100.01
		self::assertSame(10001, LineAmount::net('3', '33.335')->getMinor());
	}

	public function testLineAmountWithDiscount(): void {
		// 2 x 49.99 = 99.98, minus 10 % = 89.982 -> 89.98
		self::assertSame(8998, LineAmount::net('2', '49.99', '10')->getMinor());
	}

	public function testLineAmountNegativeQuantity(): void {
		self::assertSame(-10001, LineAmount::net('-3', '33.335')->getMinor());
	}
}
