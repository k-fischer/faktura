<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Sepa;

use OCA\Faktura\Payment\Sepa\TargetCalendar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TargetCalendarTest extends TestCase {
	public function testEaster(): void {
		self::assertSame('2024-03-31', TargetCalendar::easterSunday(2024)->format('Y-m-d'));
		self::assertSame('2026-04-05', TargetCalendar::easterSunday(2026)->format('Y-m-d'));
		self::assertSame('2027-03-28', TargetCalendar::easterSunday(2027)->format('Y-m-d'));
		self::assertSame('2038-04-25', TargetCalendar::easterSunday(2038)->format('Y-m-d'));
	}

	/** @return list<array{string, bool}> */
	public static function days(): array {
		return [
			['2026-12-24', true],   // Thursday, open
			['2026-12-25', false],
			['2026-12-26', false],  // Saturday anyway
			['2027-01-01', false],
			['2027-03-26', false],  // Good Friday
			['2027-03-29', false],  // Easter Monday
			['2027-05-01', false],
			['2027-05-13', true],   // Ascension: national holiday, TARGET open
			['2026-12-08', true],   // AT holiday, TARGET open
			['2026-10-03', false],  // Saturday
			['2026-12-12', false],  // Saturday
			['2026-12-13', false],  // Sunday
		];
	}

	#[DataProvider('days')]
	public function testBusinessDays(string $date, bool $open): void {
		self::assertSame($open, TargetCalendar::isBusinessDay($date));
	}

	public function testArithmetic(): void {
		self::assertSame('2026-12-28', TargetCalendar::onOrAfter('2026-12-25'));
		self::assertSame('2026-12-24', TargetCalendar::onOrAfter('2026-12-24'));
		// Thu 24 Dec + 1 business day = Mon 28 Dec
		self::assertSame('2026-12-28', TargetCalendar::addBusinessDays('2026-12-24', 1));
		// Thu 25 Mar 2027 + 2 = Wed 31 Mar (Good Friday and Easter Monday closed)
		self::assertSame('2027-03-31', TargetCalendar::addBusinessDays('2027-03-25', 2));
	}
}
