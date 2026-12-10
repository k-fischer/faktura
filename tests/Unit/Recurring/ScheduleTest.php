<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Recurring;

use DateTimeImmutable;
use OCA\Faktura\Recurring\Schedule;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase {
	private static function d(string $date): DateTimeImmutable {
		return new DateTimeImmutable($date);
	}

	public function testMonthEndIsKeptWithoutDrifting(): void {
		$start = self::d('2027-01-31');
		$dates = array_map(static fn (int $n) => Schedule::occurrence($start, 'monthly', $n)->format('Y-m-d'), range(0, 4));
		self::assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'], $dates);
		self::assertSame('2028-02-29', Schedule::occurrence($start, 'monthly', 13)->format('Y-m-d'));
	}

	public function testOtherFrequencies(): void {
		$start = self::d('2026-12-15');
		self::assertSame('2026-12-22', Schedule::occurrence($start, 'weekly', 1)->format('Y-m-d'));
		self::assertSame('2027-03-15', Schedule::occurrence($start, 'quarterly', 1)->format('Y-m-d'));
		self::assertSame('2027-06-15', Schedule::occurrence($start, 'halfyearly', 1)->format('Y-m-d'));
		self::assertSame('2027-12-15', Schedule::occurrence($start, 'yearly', 1)->format('Y-m-d'));
	}

	public function testNextAndPeriod(): void {
		$start = self::d('2027-01-01');
		self::assertSame('2027-02-01', Schedule::next($start, 'monthly', self::d('2027-01-01'))->format('Y-m-d'));
		self::assertSame('2027-02-01', Schedule::next($start, 'monthly', self::d('2027-01-20'))->format('Y-m-d'));
		[$from, $to] = Schedule::period($start, 'quarterly', self::d('2027-04-01'));
		self::assertSame(['2027-04-01', '2027-06-30'], [$from->format('Y-m-d'), $to->format('Y-m-d')]);
	}

	public function testPlaceholders(): void {
		$from = self::d('2027-01-01');
		$to = self::d('2027-01-31');
		self::assertSame('Wartung Jänner 2027 (01.01.2027 – 31.01.2027)', Schedule::fill('Wartung {month} ({period})', $from, $to, 'de', 'AT'));
		self::assertSame('Wartung Januar 2027', Schedule::fill('Wartung {month}', $from, $to, 'de', 'DE'));
		self::assertSame('Hosting Q1 2027, January 2027', Schedule::fill('Hosting {quarter}, {month}', $from, $to, 'en', 'AT'));
		self::assertSame('no {unknown} change', Schedule::fill('no {unknown} change', $from, $to, 'de', 'AT'));
		self::assertNull(Schedule::fill(null, $from, $to, 'de', 'AT'));
	}
}
