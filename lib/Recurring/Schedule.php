<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Recurring;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Date arithmetic for recurring invoices, independent of Nextcloud.
 *
 * Month based periods keep the day of the start date where possible: a
 * schedule starting on 31 January runs on 28/29 February, 31 March, 30 April.
 */
final class Schedule {
	/** frequency => [months, weeks] */
	public const FREQUENCIES = [
		'weekly' => [0, 1],
		'monthly' => [1, 0],
		'quarterly' => [3, 0],
		'halfyearly' => [6, 0],
		'yearly' => [12, 0],
	];

	private const MONTHS = [
		'de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
		'de_AT' => ['Jänner', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
		'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
	];

	/** The n-th date of the schedule (0 = start). */
	public static function occurrence(DateTimeImmutable $start, string $frequency, int $n): DateTimeImmutable {
		[$months, $weeks] = self::FREQUENCIES[$frequency] ?? throw new InvalidArgumentException('Unknown frequency ' . $frequency);
		if ($weeks > 0) {
			return $start->modify(sprintf('+%d days', 7 * $weeks * $n));
		}
		$total = (int)$start->format('n') - 1 + $months * $n;
		$year = (int)$start->format('Y') + intdiv($total, 12);
		$month = $total % 12 + 1;
		$first = $start->setDate($year, $month, 1);
		$day = min((int)$start->format('j'), (int)$first->format('t'));
		return $start->setDate($year, $month, $day);
	}

	/** Next date after $current, keeping the rhythm of $start. */
	public static function next(DateTimeImmutable $start, string $frequency, DateTimeImmutable $current): DateTimeImmutable {
		for ($n = 1; $n < 10000; $n++) {
			$date = self::occurrence($start, $frequency, $n);
			if ($date > $current) {
				return $date;
			}
		}
		throw new InvalidArgumentException('Schedule out of range');
	}

	/**
	 * Service period that starts on $date and ends the day before the next one.
	 *
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
	 */
	public static function period(DateTimeImmutable $start, string $frequency, DateTimeImmutable $date): array {
		return [$date, self::next($start, $frequency, $date)->modify('-1 day')];
	}

	/**
	 * Replaces {period}, {month}, {quarter} and {year} in a text with values
	 * of the service period, e.g. "Wartung {month}" -> "Wartung Jänner 2027".
	 */
	public static function fill(?string $text, DateTimeImmutable $from, DateTimeImmutable $to, string $language, string $country): ?string {
		if ($text === null || !str_contains($text, '{')) {
			return $text;
		}
		$names = self::MONTHS[$language === 'en' ? 'en' : ($country === 'AT' ? 'de_AT' : 'de')];
		$format = $language === 'en' ? 'Y-m-d' : 'd.m.Y';
		return strtr($text, [
			'{period}' => $from->format($format) . ' – ' . $to->format($format),
			'{month}' => $names[(int)$from->format('n') - 1] . ' ' . $from->format('Y'),
			'{quarter}' => 'Q' . (intdiv((int)$from->format('n') - 1, 3) + 1) . ' ' . $from->format('Y'),
			'{year}' => $from->format('Y'),
		]);
	}
}
