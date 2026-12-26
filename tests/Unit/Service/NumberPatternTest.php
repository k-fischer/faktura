<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Faktura\Service\NumberPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NumberPatternTest extends TestCase {
	public static function formatProvider(): array {
		return [
			'default invoice' => ['RE-{YYYY}-{NNNN}', 1, 'RE-2026-0001'],
			'short year and month' => ['{YY}{MM}-{NNN}', 42, '2612-042'],
			'counter wider than padding' => ['R{NN}', 1234, 'R1234'],
			'continuous' => ['{NNNNNN}', 7, '000007'],
		];
	}

	#[DataProvider('formatProvider')]
	public function testFormat(string $pattern, int $counter, string $expected): void {
		self::assertSame($expected, (new NumberPattern($pattern))->format($counter, new DateTimeImmutable('2026-12-09')));
	}

	public function testYearlyReset(): void {
		self::assertTrue((new NumberPattern('RE-{YYYY}-{NNNN}'))->usesYearlyReset());
		self::assertTrue((new NumberPattern('{YY}{NNN}'))->usesYearlyReset());
		self::assertFalse((new NumberPattern('{MM}-{NNNN}'))->usesYearlyReset());
	}

	public static function invalidProvider(): array {
		return [
			'no counter' => ['RE-{YYYY}'],
			'two counters' => ['{NN}-{NN}'],
			'unknown token' => ['{DD}-{NNN}'],
			'stray brace' => ['RE{-{NNN}'],
		];
	}

	#[DataProvider('invalidProvider')]
	public function testInvalidPatterns(string $pattern): void {
		$this->expectException(InvalidArgumentException::class);
		new NumberPattern($pattern);
	}

	public function testParseReadsBackItsOwnNumbersOnly(): void {
		$date = new DateTimeImmutable('2026-03-05');
		foreach ([['RE-{YYYY}-{NNNN}', 2026], ['{YY}{MM}/{NNN}', 2026], ['K-{NNNNN}', 0], ['A.{N}', 0]] as [$text, $year]) {
			$pattern = new NumberPattern($text);
			foreach ([1, 7, 123456] as $counter) {
				self::assertSame([$year, $counter], $pattern->parse($pattern->format($counter, $date)), $text);
			}
		}
		$pattern = new NumberPattern('RE-{YYYY}-{NNNN}');
		foreach (['', 'RE-2026-12', 'RK-2026-0001', 'RE-2026-0001x', 'ALT-7'] as $other) {
			self::assertNull($pattern->parse($other), $other);
		}
		self::assertNull((new NumberPattern('A.{N}'))->parse('AB1'));
	}

	public function testCounterMustBePositive(): void {
		$this->expectException(InvalidArgumentException::class);
		(new NumberPattern('{NNN}'))->format(0, new DateTimeImmutable());
	}
}
