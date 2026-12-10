<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

/**
 * SEPA direct debit scheme, written as LclInstrm/Cd.
 *
 * CORE: consumers and businesses; the debtor may claim a refund without
 * reason within 8 weeks (13 months for unauthorised collections).
 * B2B: debtors that are not consumers only; no refund right, the debtor
 * must confirm the mandate to their own bank before the first collection.
 */
enum Scheme: string {
	case Core = 'CORE';
	case B2B = 'B2B';

	public function sortOrder(): int {
		return $this === self::Core ? 0 : 1;
	}
}
