<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Country;

use DateTimeImmutable;
use OCA\Faktura\Country\At\AtCountryModule;
use OCA\Faktura\Country\De\DeCountryModule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TravelAllowanceTest extends TestCase {
	/** @return array<string, array{string, string, int}> */
	public static function austria(): array {
		return [
			'3 h, nothing' => ['2026-03-02 08:00', '2026-03-02 11:00', 0],
			'3 h 10 min, 4/12' => ['2026-03-02 08:00', '2026-03-02 11:10', 1000],
			'7 h, 7/12' => ['2026-03-02 08:00', '2026-03-02 15:00', 1750],
			'12 h, full day' => ['2026-03-02 07:00', '2026-03-02 19:00', 3000],
			'30 h, 1 day + 6/12' => ['2026-03-02 08:00', '2026-03-03 14:00', 4500],
			'2024 rate' => ['2024-03-02 07:00', '2024-03-02 20:00', 2640],
		];
	}

	#[DataProvider('austria')]
	public function testAustria(string $start, string $end, int $expected): void {
		$r = (new AtCountryModule())->getTravelAllowance(new DateTimeImmutable($start), new DateTimeImmutable($end));
		$this->assertSame($expected, $r['perDiemCents']);
		$this->assertSame(str_starts_with($start, '2024') ? 42 : 50, $r['kmRateCents']);
	}

	/** @return array<string, array{string, string, int}> */
	public static function germany(): array {
		return [
			'8 h, nothing' => ['2026-03-02 08:00', '2026-03-02 16:00', 0],
			'9 h' => ['2026-03-02 08:00', '2026-03-02 17:00', 1400],
			'overnight' => ['2026-03-02 18:00', '2026-03-03 10:00', 2800],
			'3 days' => ['2026-03-02 08:00', '2026-03-04 18:00', 5600],
		];
	}

	#[DataProvider('germany')]
	public function testGermany(string $start, string $end, int $expected): void {
		$r = (new DeCountryModule())->getTravelAllowance(new DateTimeImmutable($start), new DateTimeImmutable($end));
		$this->assertSame($expected, $r['perDiemCents']);
		$this->assertSame(30, $r['kmRateCents']);
	}
}
