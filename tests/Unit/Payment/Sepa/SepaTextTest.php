<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Sepa;

use InvalidArgumentException;
use OCA\Faktura\Payment\Sepa\SepaText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SepaTextTest extends TestCase {
	public static function transliterationProvider(): array {
		return [
			'umlauts' => ['Grün-Weiß Fördermitglied Äpfel Öl Übung', 'Gruen-Weiss Foerdermitglied Aepfel Oel Uebung'],
			'accents' => ['Café Zoë Łódź Dvořák', 'Cafe Zoe Lodz Dvorak'],
			'typographic quotes and dashes' => ['„Müller“ – ‚Söhne‘', "Mueller - 'Soehne'"],
			'ampersand and euro' => ['Müller & Söhne 100€', 'Mueller + Soehne 100EUR'],
			'unsupported characters become spaces, collapsed' => ['A#B;;C  *  D', 'A B C D'],
			'allowed punctuation kept' => ["RE-2026/0001 (Teil 1): ok? 1,50.+'", "RE-2026/0001 (Teil 1): ok? 1,50.+'"],
			'non-latin removed' => ['Ελλάδα Test', 'Test'],
		];
	}

	#[DataProvider('transliterationProvider')]
	public function testConvert(string $input, string $expected): void {
		self::assertSame($expected, SepaText::convert($input, 140));
	}

	public function testTruncation(): void {
		$name = SepaText::name(str_repeat('Ä', 50));
		self::assertSame(70, strlen($name));
		self::assertSame(str_repeat('Ae', 35), $name);
		self::assertSame(140, strlen(SepaText::remittance(str_repeat('x', 200))));
		// No trailing space after truncation
		self::assertSame('abc', SepaText::convert('abc def', 4));
	}

	public function testEmptyNameRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		SepaText::name('Ελλάδα');
	}

	public static function identifierProvider(): array {
		return [
			'plain' => ['RE-2026-0001', true],
			'all allowed chars' => ["A/b-c?d:e(f)g.h,i'j+k", true],
			'35 chars' => [str_repeat('A', 35), true],
			'36 chars' => [str_repeat('A', 36), false],
			'space' => ['RE 2026', false],
			'umlaut' => ['MÜLLER-1', false],
			'leading slash' => ['/RE1', false],
			'trailing slash' => ['RE1/', false],
			'double slash' => ['RE//1', false],
			'empty' => ['', false],
		];
	}

	#[DataProvider('identifierProvider')]
	public function testIdentifier(string $value, bool $valid): void {
		self::assertSame($valid, SepaText::isValidIdentifier($value));
	}
}
