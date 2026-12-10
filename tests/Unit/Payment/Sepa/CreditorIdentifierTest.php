<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Sepa;

use InvalidArgumentException;
use OCA\Faktura\Payment\Sepa\CreditorIdentifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CreditorIdentifierTest extends TestCase {
	public static function provider(): array {
		return [
			// Deutsche Bundesbank test creditor id
			'DE test id' => ['DE98ZZZ09999999999', true],
			// Published Austrian example
			'AT example' => ['AT61ZZZ01234567890', true],
			'business code is not part of the check' => ['DE98ABC09999999999', true],
			'lower case and spaces' => ['de98 zzz 0999 9999 999', true],
			'wrong check digits' => ['DE97ZZZ09999999999', false],
			'national id changed' => ['DE98ZZZ09999999998', false],
			'DE too long' => ['DE98ZZZ099999999990', false],
			'AT too short' => ['AT61ZZZ0123456789', false],
			'non-SEPA country' => ['US98ZZZ09999999999', false],
			'garbage' => ['ZZZ', false],
		];
	}

	#[DataProvider('provider')]
	public function testIsValid(string $ci, bool $expected): void {
		self::assertSame($expected, CreditorIdentifier::isValid($ci));
	}

	public function testCheckDigits(): void {
		self::assertSame('98', CreditorIdentifier::checkDigits('DE', '09999999999'));
		self::assertSame('61', CreditorIdentifier::checkDigits('AT', '01234567890'));
	}

	public function testAssertValidNormalizes(): void {
		self::assertSame('DE98ZZZ09999999999', CreditorIdentifier::assertValid('de98zzz09999999999'));
		$this->expectException(InvalidArgumentException::class);
		CreditorIdentifier::assertValid('DE00ZZZ09999999999');
	}
}
