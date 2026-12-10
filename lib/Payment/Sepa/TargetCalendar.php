<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use DateTimeImmutable;

/**
 * TARGET2 (T2) business days, which SEPA direct debits settle on.
 *
 * Closed: Saturdays, Sundays, 1 January, Good Friday, Easter Monday,
 * 1 May, 25 and 26 December (ECB, unchanged since 2002; the T2 consolidation
 * in 2023 kept these closing days). National bank holidays are not TARGET
 * holidays: a collection on e.g. 8 December (AT) or 3 October (DE) is valid.
 */
final class TargetCalendar {
	public static function isBusinessDay(string $date): bool {
		$d = MandateLifecycle::parseDate($date);
		if ((int)$d->format('N') >= 6) {
			return false;
		}
		$md = $d->format('m-d');
		if (in_array($md, ['01-01', '05-01', '12-25', '12-26'], true)) {
			return false;
		}
		$easter = self::easterSunday((int)$d->format('Y'));
		$ymd = $d->format('Y-m-d');
		return $ymd !== $easter->modify('-2 days')->format('Y-m-d')
			&& $ymd !== $easter->modify('+1 day')->format('Y-m-d');
	}

	/** First business day on or after $date. */
	public static function onOrAfter(string $date): string {
		$d = MandateLifecycle::parseDate($date);
		while (!self::isBusinessDay($d->format('Y-m-d'))) {
			$d = $d->modify('+1 day');
		}
		return $d->format('Y-m-d');
	}

	/** The $n-th business day after $date ($n >= 1). */
	public static function addBusinessDays(string $date, int $n): string {
		$d = MandateLifecycle::parseDate($date);
		while ($n > 0) {
			$d = $d->modify('+1 day');
			if (self::isBusinessDay($d->format('Y-m-d'))) {
				$n--;
			}
		}
		return $d->format('Y-m-d');
	}

	/** Gregorian Easter Sunday (anonymous Gregorian algorithm). */
	public static function easterSunday(int $year): DateTimeImmutable {
		$a = $year % 19;
		$b = intdiv($year, 100);
		$c = $year % 100;
		$d = intdiv($b, 4);
		$e = $b % 4;
		$f = intdiv($b + 8, 25);
		$g = intdiv($b - $f + 1, 3);
		$h = (19 * $a + $b - $d - $g + 15) % 30;
		$i = intdiv($c, 4);
		$k = $c % 4;
		$l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
		$m = intdiv($a + 11 * $h + 22 * $l, 451);
		$month = intdiv($h + $l - 7 * $m + 114, 31);
		$day = (($h + $l - 7 * $m + 114) % 31) + 1;
		return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
	}
}
