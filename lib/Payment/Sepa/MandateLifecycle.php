<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;

/**
 * Pure rules for SEPA mandates: 36-month expiry and sequence types.
 *
 * Expiry (EPC SDD Core / B2B rulebooks): a mandate is no longer valid if no
 * collection has been presented for 36 months. The period runs from the due
 * date of the last presented collection (even if it was rejected, returned
 * or refunded). For a mandate that was never used we conservatively count
 * from the date of signature, which is common practice.
 *
 * Expiry is derived on demand instead of being flipped by a background job,
 * so a stale `status` column can never allow a collection.
 */
final class MandateLifecycle {
	public const EXPIRY_MONTHS = 36;

	/**
	 * First day on which the mandate is expired, "Y-m-d".
	 * Month arithmetic is clamped to the end of the month
	 * (2024-02-29 + 36 months = 2027-02-28, not 2027-03-01).
	 */
	public static function expiresOn(string $signedOn, ?string $lastUsedOn): string {
		$base = self::parseDate($lastUsedOn ?? $signedOn);
		return self::addMonthsClamped($base, self::EXPIRY_MONTHS)->format('Y-m-d');
	}

	public static function isExpiredOn(string $signedOn, ?string $lastUsedOn, string $date): bool {
		return self::parseDate($date)->format('Y-m-d') >= self::expiresOn($signedOn, $lastUsedOn);
	}

	/**
	 * Why the mandate cannot be collected on $collectionDate, or null if it can.
	 */
	public static function unusableReason(DirectDebitMandate $mandate, string $collectionDate): ?string {
		if ($mandate->status === MandateState::STATUS_REVOKED) {
			return 'revoked';
		}
		if ($mandate->status === MandateState::STATUS_EXPIRED
			|| self::isExpiredOn($mandate->signedOn, $mandate->lastUsedOn, $collectionDate)) {
			return 'expired (no collection for ' . self::EXPIRY_MONTHS . ' months)';
		}
		if ($mandate->status !== MandateState::STATUS_ACTIVE) {
			return 'status ' . $mandate->status;
		}
		if ($mandate->sequenceState === MandateState::SEQUENCE_FINAL) {
			return 'already used for its final / one-off collection';
		}
		if (self::parseDate($collectionDate)->format('Y-m-d') < self::parseDate($mandate->signedOn)->format('Y-m-d')) {
			return 'signed after the collection date';
		}
		return null;
	}

	public static function isUsableOn(DirectDebitMandate $mandate, string $collectionDate): bool {
		return self::unusableReason($mandate, $collectionDate) === null;
	}

	/**
	 * Sequence type for the next collection.
	 *
	 * @param bool $useRecurringForFirst Since November 2016 the EPC rulebook
	 *                                   allows RCUR for the first collection too. Default false keeps
	 *                                   the classic FRST, which all AT/DE banks still accept.
	 * @throws LogicException if the mandate allows no further collection
	 */
	public static function nextSequenceType(string $mandateType, string $sequenceState, bool $useRecurringForFirst = false): SequenceType {
		if ($sequenceState === MandateState::SEQUENCE_FINAL) {
			throw new LogicException('Mandate allows no further collection');
		}
		if ($mandateType === MandateState::TYPE_ONE_OFF) {
			return SequenceType::OneOff;
		}
		if ($mandateType !== MandateState::TYPE_RECURRING) {
			throw new InvalidArgumentException('Unknown mandate type: ' . $mandateType);
		}
		return match ($sequenceState) {
			MandateState::SEQUENCE_FIRST => $useRecurringForFirst ? SequenceType::Recurring : SequenceType::First,
			MandateState::SEQUENCE_RECURRING => SequenceType::Recurring,
			default => throw new InvalidArgumentException('Unknown sequence state: ' . $sequenceState),
		};
	}

	/** True if the sequence type may be used with the given mandate type. */
	public static function isSequenceTypeAllowed(string $mandateType, SequenceType $type): bool {
		return $mandateType === MandateState::TYPE_ONE_OFF
			? $type === SequenceType::OneOff
			: $type !== SequenceType::OneOff;
	}

	/**
	 * Sequence state to store once a collection has been presented
	 * (set last_used_on to its due date at the same time).
	 */
	public static function stateAfterCollection(SequenceType $type): string {
		return match ($type) {
			SequenceType::OneOff, SequenceType::Final => MandateState::SEQUENCE_FINAL,
			SequenceType::First, SequenceType::Recurring => MandateState::SEQUENCE_RECURRING,
		};
	}

	/** @throws InvalidArgumentException */
	public static function parseDate(string $date): DateTimeImmutable {
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
		if ($parsed === false || $parsed->format('Y-m-d') !== substr($date, 0, 10)) {
			throw new InvalidArgumentException('Invalid date (expected Y-m-d): ' . $date);
		}
		return $parsed;
	}

	private static function addMonthsClamped(DateTimeImmutable $date, int $months): DateTimeImmutable {
		$year = (int)$date->format('Y');
		$month = (int)$date->format('n') + $months;
		$year += intdiv($month - 1, 12);
		$month = ($month - 1) % 12 + 1;
		$firstOfMonth = $date->setDate($year, $month, 1);
		$day = min((int)$date->format('j'), (int)$firstOfMonth->format('t'));
		return $date->setDate($year, $month, $day);
	}
}
