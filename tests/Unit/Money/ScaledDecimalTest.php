<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Money;

use InvalidArgumentException;
use OCA\Faktura\Money\ScaledDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScaledDecimalTest extends TestCase {
	public static function roundTripProvider(): array {
		return [
			'integer' => ['7', 7_000_000],
			'rate' => ['4.9', 4_900_000],
			'six decimals' => ['0.012500', 12_500],
			'negative' => ['-3.5', -3_500_000],
			'zero' => ['0', 0],
			'large quantity' => ['1234567890123.123456', 1_234_567_890_123_123_456],
		];
	}

	#[DataProvider('roundTripProvider')]
	public function testRoundTrip(string $input, int $scaled): void {
		self::assertSame($scaled, ScaledDecimal::toInt($input));
		self::assertSame(ScaledDecimal::toString($scaled), ScaledDecimal::toString(ScaledDecimal::toInt(ScaledDecimal::toString($scaled))));
	}

	public function testToStringStripsTrailingZeros(): void {
		self::assertSame('4.9', ScaledDecimal::toString(4_900_000));
		self::assertSame('0.0125', ScaledDecimal::toString(12_500));
		self::assertSame('20', ScaledDecimal::toString(20_000_000));
		self::assertSame('-3.5', ScaledDecimal::toString(-3_500_000));
	}

	public function testTooManyDecimalsIsRejectedNotRounded(): void {
		$this->expectException(InvalidArgumentException::class);
		ScaledDecimal::toInt('0.0000001');
	}

	public function testOutOfRangeIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		ScaledDecimal::toInt('9223372036855');
	}
}
