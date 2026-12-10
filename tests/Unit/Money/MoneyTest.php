<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Money;

use InvalidArgumentException;
use OCA\Faktura\Money\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase {
	public static function roundingProvider(): array {
		return [
			'exact' => ['12.34', 1234],
			'half rounds up' => ['0.005', 1],
			'below half rounds down' => ['0.0049999', 0],
			'negative half rounds away from zero' => ['-0.005', -1],
			'negative below half' => ['-0.0049', 0],
			'integer string' => ['7', 700],
			'many decimals' => ['1.23456789', 123],
		];
	}

	#[DataProvider('roundingProvider')]
	public function testOfRoundsCommercially(string $input, int $expectedMinor): void {
		self::assertSame($expectedMinor, Money::of($input)->getMinor());
	}

	public function testToDecimalStringAlwaysHasTwoPlaces(): void {
		self::assertSame('5.00', Money::ofMinor(500)->toDecimalString());
		self::assertSame('-0.07', Money::ofMinor(-7)->toDecimalString());
	}

	public function testArithmetic(): void {
		$a = Money::of('10.10');
		$b = Money::of('0.20');
		self::assertSame(1030, $a->plus($b)->getMinor());
		self::assertSame(990, $a->minus($b)->getMinor());
		self::assertSame(-1010, $a->negated()->getMinor());
	}

	public function testClassicFloatTrapIsExact(): void {
		// 0.1 + 0.2 !== 0.3 with floats
		self::assertTrue(Money::of('0.1')->plus(Money::of('0.2'))->equals(Money::of('0.3')));
	}

	public function testMultipliedByRoundsOnce(): void {
		self::assertSame(3333, Money::of('100.00')->multipliedBy('0.33333')->getMinor());
		self::assertSame(2, Money::of('0.01')->multipliedBy('1.5')->getMinor()); // 0.015 -> 0.02
	}

	public static function percentageProvider(): array {
		return [
			'AT 20 %' => ['100.00', '20', 2000],
			'DE 19 % with rounding' => ['10.55', '19', 200],   // 2.0045 -> 2.00
			'DE 7 % half up' => ['0.50', '7', 4],              // 0.035 -> 0.04
			'AT 4.9 %' => ['33.33', '4.9', 163],               // 1.63317 -> 1.63
			'negative (credit note)' => ['-0.50', '7', -4],    // -0.035 -> -0.04
		];
	}

	#[DataProvider('percentageProvider')]
	public function testPercentage(string $base, string $rate, int $expectedMinor): void {
		self::assertSame($expectedMinor, Money::of($base)->percentage($rate)->getMinor());
	}

	public function testCurrencyMismatchThrows(): void {
		$this->expectException(InvalidArgumentException::class);
		Money::of('1', 'EUR')->plus(Money::of('1', 'CHF'));
	}

	public function testInvalidCurrencyThrows(): void {
		$this->expectException(InvalidArgumentException::class);
		Money::of('1', 'EURO');
	}

	public function testCurrencyIsNormalized(): void {
		self::assertSame('CHF', Money::of('1', 'chf')->getCurrency());
	}
}
