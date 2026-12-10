<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Dunning;

use DateTimeImmutable;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Default interest: simple interest on the open amount, actual days / 365,
 * from the day after the due date up to and including the reminder date.
 *
 * The rate is entered by the user (percent per year). The statutory rates
 * depend on the base rate, which changes twice a year, and on whether the
 * customer is a business or a consumer; see ROADMAP.md.
 */
final class Interest {
	public static function days(DateTimeImmutable $dueDate, DateTimeImmutable $until): int {
		$days = (int)$dueDate->diff($until)->format('%r%a');
		return max(0, $days);
	}

	/** @param int $rateE6 percent per year, scaled by 10^6 */
	public static function amount(Money $open, int $rateE6, int $days): Money {
		if ($rateE6 <= 0 || $days <= 0 || $open->getMinor() <= 0) {
			return Money::zero($open->getCurrency());
		}
		$cents = BigDecimal::of($open->getMinor())
			->multipliedBy(ScaledDecimal::toString($rateE6))
			->multipliedBy($days)
			->dividedBy(36500, 0, RoundingMode::HALF_UP);
		return Money::ofMinor($cents->toInt(), $open->getCurrency());
	}
}
