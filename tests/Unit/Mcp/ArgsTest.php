<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Mcp;

use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Mcp\Args;
use PHPUnit\Framework\TestCase;

final class ArgsTest extends TestCase {
	private static function args(array $values, ?int $company = null): Args {
		return new Args($values, static fn (): ?int => $company);
	}

	public function testFloatsBecomeExactDecimalStrings(): void {
		$args = self::args(['lines' => [['quantity' => 1.5, 'unitPrice' => 120.0, 'discountPercent' => 0.1 + 0.2]], 'n' => 3]);
		self::assertSame([['quantity' => '1.5', 'unitPrice' => '120', 'discountPercent' => '0.3']], $args->all()['lines']);
		self::assertSame(3, $args->int('n'));
	}

	public function testCompanyIdDefaultsToTheOnlyCompany(): void {
		self::assertSame(4, self::args([], 4)->companyId());
		self::assertSame(9, self::args(['companyId' => '9'], 4)->companyId());
		$this->expectException(ValidationException::class);
		self::args([])->companyId();
	}

	public function testInputLeavesOutIds(): void {
		self::assertSame(['name' => 'x'], self::args(['companyId' => 1, 'id' => 2, 'name' => 'x'])->input());
	}

	public function testTypeErrors(): void {
		try {
			self::args(['id' => 'abc'])->int('id');
			self::fail('expected validation error');
		} catch (ValidationException $e) {
			self::assertSame(['id' => 'Must be an integer'], $e->errors);
		}
		self::assertTrue(self::args(['b' => 'true'])->bool('b'));
		$this->expectException(ValidationException::class);
		self::args(['s' => 'x'])->oneOf('s', ['a', 'b']);
	}
}
