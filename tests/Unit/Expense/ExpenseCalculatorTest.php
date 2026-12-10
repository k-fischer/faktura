<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

use OCA\Faktura\Expense\ExpenseCalculator;
use PHPUnit\Framework\TestCase;

final class ExpenseCalculatorTest extends TestCase {
	public function testGrossIsSplitAndKeptExactly(): void {
		// 119.00 gross at 19 % = 100.00 + 19.00
		self::assertSame(['net' => 10000, 'tax' => 1900, 'gross' => 11900], ExpenseCalculator::split(11900, 19_000_000, true));
		// 10.00 gross at 20 % = 8.33 + 1.67
		self::assertSame(['net' => 833, 'tax' => 167, 'gross' => 1000], ExpenseCalculator::split(1000, 20_000_000, true));
		// 0 %
		self::assertSame(['net' => 4990, 'tax' => 0, 'gross' => 4990], ExpenseCalculator::split(4990, 0, true));
		// reversal: negative amounts
		self::assertSame(['net' => -833, 'tax' => -167, 'gross' => -1000], ExpenseCalculator::split(-1000, 20_000_000, true));
		// 13 % (AT)
		self::assertSame(['net' => 10000, 'tax' => 1300, 'gross' => 11300], ExpenseCalculator::split(11300, 13_000_000, true));
	}

	public function testNetAmount(): void {
		self::assertSame(['net' => 833, 'tax' => 167, 'gross' => 1000], ExpenseCalculator::split(833, 20_000_000, false));
	}

	public function testDeductibleTax(): void {
		self::assertSame(1900, ExpenseCalculator::deductibleTax(1900, true, 0, false));
		self::assertSame(0, ExpenseCalculator::deductibleTax(1900, true, 0, true));
		self::assertSame(0, ExpenseCalculator::deductibleTax(1900, false, 0, false));
		// 30 % private
		self::assertSame(1330, ExpenseCalculator::deductibleTax(1900, true, 30_000_000, false));
		self::assertSame(7000, ExpenseCalculator::businessShare(10000, 30_000_000));
	}
}
