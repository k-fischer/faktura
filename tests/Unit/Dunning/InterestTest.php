<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Dunning;

use DateTimeImmutable;
use OCA\Faktura\Dunning\Interest;
use OCA\Faktura\Money\Money;
use PHPUnit\Framework\TestCase;

final class InterestTest extends TestCase {
	public function testDays(): void {
		self::assertSame(30, Interest::days(new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2027-01-31')));
		self::assertSame(0, Interest::days(new DateTimeImmutable('2027-02-01'), new DateTimeImmutable('2027-01-31')));
	}

	public function testSimpleInterestIsRoundedHalfUp(): void {
		// 1,000.00 * 11.27 % * 30 / 365 = 9.2630... -> 9.26
		self::assertSame(926, Interest::amount(Money::of('1000.00'), 11_270_000, 30)->getMinor());
		// 333.33 * 4 % * 1 / 365 = 0.0365 -> 0.04
		self::assertSame(4, Interest::amount(Money::of('333.33'), 4_000_000, 1)->getMinor());
	}

	public function testNoRateNoInterest(): void {
		self::assertSame(0, Interest::amount(Money::of('1000.00'), 0, 30)->getMinor());
		self::assertSame(0, Interest::amount(Money::of('1000.00'), 9_000_000, 0)->getMinor());
	}
}
