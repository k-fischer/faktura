<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Faktura\Service\LocalDate;

/**
 * The day the app calls today. PHP runs in UTC here as in Nextcloud, so
 * date() is still the day before in the first hours after midnight.
 */
final class LocalClock {
	/** Like date(), optionally of another day such as "-60 days". */
	public static function date(string $format, string $modify = 'now'): string {
		return (new DateTimeImmutable($modify, new DateTimeZone(LocalDate::TIMEZONE)))->format($format);
	}
}
