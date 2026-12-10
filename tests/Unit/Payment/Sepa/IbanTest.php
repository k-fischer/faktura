<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Sepa;

use InvalidArgumentException;
use OCA\Faktura\Payment\Sepa\Bic;
use OCA\Faktura\Payment\Sepa\Iban;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IbanTest extends TestCase {
	public static function validProvider(): array {
		return [
			'DE' => ['DE89370400440532013000'],
			'AT' => ['AT611904300234573201'],
			'AT with spaces, lower case' => ['at61 1904 3002 3457 3201'],
			'CH (non-EEA)' => ['CH9300762011623852957'],
			'GB (non-EEA)' => ['GB29NWBK60161331926819'],
			'FR with letters in BBAN' => ['FR1420041010050500013M02606'],
			'NO shortest' => ['NO9386011117947'],
			'MT longest' => ['MT84MALT011000012345MTLCAST001S'],
		];
	}

	#[DataProvider('validProvider')]
	public function testValid(string $iban): void {
		self::assertTrue(Iban::isValid($iban));
	}

	public static function invalidProvider(): array {
		return [
			'wrong check digits' => ['DE88370400440532013000'],
			'one digit changed' => ['DE89370400440532013001'],
			'too short for DE' => ['DE8937040044053201300'],
			'too long for AT' => ['AT6119043002345732011'],
			'non-SEPA country' => ['US64SVBKUS6S3300958879'],
			'unknown country' => ['XX89370400440532013000'],
			'special characters' => ['DE89-3704-0044-0532-0130-00'],
			'empty' => [''],
		];
	}

	#[DataProvider('invalidProvider')]
	public function testInvalid(string $iban): void {
		self::assertFalse(Iban::isValid($iban));
	}

	public function testNormalizeAndFormat(): void {
		self::assertSame('AT611904300234573201', Iban::assertValid(' at61 1904 3002 3457 3201 '));
		self::assertSame('DE89 3704 0044 0532 0130 00', Iban::format('DE89370400440532013000'));
	}

	public function testAssertValidThrows(): void {
		$this->expectException(InvalidArgumentException::class);
		Iban::assertValid('DE00370400440532013000');
	}

	public function testEeaClassification(): void {
		self::assertFalse(Iban::isOutsideEea('DE89370400440532013000'));
		self::assertFalse(Iban::isOutsideEea('AT611904300234573201'));
		self::assertTrue(Iban::isOutsideEea('CH9300762011623852957'));
		self::assertTrue(Iban::isOutsideEea('GB29NWBK60161331926819'));
	}

	public static function bicProvider(): array {
		return [
			'8 characters' => ['COBADEFF', true, true],
			'11 characters' => ['COBADEFFXXX', true, true],
			'lower case with space' => ['gibA ATWW', true, true],
			'digits in institution code (2014+)' => ['1BANDEFF', true, false],
			'location 2nd char O (not in 2009 schema)' => ['ABCDDEFO', true, false],
			'9 characters' => ['COBADEFFX', false, false],
			'digit in country' => ['COBAD1FF', false, false],
			'empty' => ['', false, false],
		];
	}

	#[DataProvider('bicProvider')]
	public function testBic(string $bic, bool $valid, bool $valid2009): void {
		self::assertSame($valid, Bic::isValid($bic));
		self::assertSame($valid2009, Bic::isValidFor2009Schema($bic));
	}

	public function testWellFormedAcceptsNonSepaCountriesButChecksLengthOfKnownOnes(): void {
		self::assertTrue(Iban::isWellFormed('BR15 0000 0000 0000 1093 2840 814P2'), 'Brazil: not SEPA, but a valid IBAN');
		self::assertFalse(Iban::isValid('BR1500000000000010932840814P2'));
		self::assertFalse(Iban::isWellFormed('AT61190430023457320'), 'AT IBAN one digit short');
		self::assertFalse(Iban::isWellFormed('AT621904300234573201'), 'wrong check digits');
	}

	public function testMask(): void {
		self::assertSame('AT02 **** 3600', Iban::mask('AT02 2050 3021 0102 3600'));
		self::assertSame('DE89 **** 3000', Iban::mask('DE89370400440532013000'));
		self::assertSame('', Iban::mask(''));
	}

	public function testSameBank(): void {
		self::assertTrue(Iban::sameBank('DE89370400440532013000', null, 'DE62 3704 0044 0532 0130 01', null));
		self::assertFalse(Iban::sameBank('DE89370400440532013000', null, 'DE02120300000000202051', null));
		self::assertTrue(Iban::sameBank('AT611904300234573201', null, 'AT341904300234573299', null));
		self::assertFalse(Iban::sameBank('AT611904300234573201', null, 'DE89370400440532013000', null));
		self::assertTrue(Iban::sameBank('FR1420041010050500013M02606', 'PSSTFRPPXXX', 'FR7630006000011234567890189', 'PSSTFRPP'));
		self::assertFalse(Iban::sameBank('FR1420041010050500013M02606', null, 'FR7630006000011234567890189', null));
	}
}
