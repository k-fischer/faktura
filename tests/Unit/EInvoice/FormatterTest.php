<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use DateTimeImmutable;
use OCA\Faktura\EInvoice\Formatter;
use OCA\Faktura\Money\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FormatterTest extends TestCase {
	public static function numbers(): iterable {
		yield ['de', '1234567.5', 2, 6, '1.234.567,50'];
		yield ['en', '1234567.5', 2, 6, '1,234,567.50'];
		yield ['de', '7.5', 0, 6, '7,5'];
		yield ['de', '8', 0, 6, '8'];
		yield ['de', '0.125', 2, 6, '0,125'];
		yield ['de', '0.1234567', 0, 6, '0,123457'];
		yield ['de', '-1000', 2, 2, '-1.000,00'];
		yield ['de', '999', 0, 2, '999'];
		yield ['de', '0', 2, 2, '0,00'];
	}

	#[DataProvider('numbers')]
	public function testNumber(string $lang, string $value, int $min, int $max, string $expected): void {
		$this->assertSame($expected, (new Formatter($lang))->number($value, $min, $max));
	}

	public function testMoney(): void {
		$this->assertSame('1.980,00 €', (new Formatter('de'))->money(Money::of('1980')));
		$this->assertSame('€ 0.05', (new Formatter('en'))->money(Money::of('0.05')));
		$this->assertSame('12,00 CHF', (new Formatter('de'))->money(Money::of('12', 'CHF')));
	}

	public function testPercentAndDate(): void {
		$f = new Formatter('de');
		$this->assertSame('20 %', $f->percent('20.000000'));
		$this->assertSame('4,9 %', $f->percent('4.9'));
		$this->assertSame('09.12.2026', $f->date(new DateTimeImmutable('2026-12-09')));
		$this->assertSame('', $f->date(null));
		$this->assertSame('2026-12-09', (new Formatter('en'))->date(new DateTimeImmutable('2026-12-09')));
	}
}
