<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

/**
 * SEPA direct debit sequence type (SeqTp), set per PmtInf block.
 *
 * Since rulebook version 9.0 (November 2016) the EPC no longer requires FRST
 * for the first collection of a recurrent mandate: RCUR may be used for all
 * collections, and the lead time is D-1 for every sequence type. FRST is
 * still accepted and still used by many creditors, so both are supported
 * (see MandateLifecycle::nextSequenceType()).
 */
enum SequenceType: string {
	case First = 'FRST';
	case Recurring = 'RCUR';
	case Final = 'FNAL';
	case OneOff = 'OOFF';

	/** Order of PmtInf blocks in a file (stable output). */
	public function sortOrder(): int {
		return match ($this) {
			self::First => 0,
			self::Recurring => 1,
			self::Final => 2,
			self::OneOff => 3,
		};
	}
}
