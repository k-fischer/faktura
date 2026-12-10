<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

/**
 * Values of the mandate columns mandate_type, sequence_state and status.
 *
 * Kept outside the entity so the pure SEPA services do not depend on the
 * Nextcloud OCP classes (unit tests run without a server).
 */
final class MandateState {
	public const TYPE_RECURRING = 'recurring';
	public const TYPE_ONE_OFF = 'one_off';

	/** Next collection is the first one (FRST, or OOFF for one-off mandates). */
	public const SEQUENCE_FIRST = 'first';
	/** At least one collection was presented; next one is RCUR. */
	public const SEQUENCE_RECURRING = 'recurring';
	/** No further collection allowed (OOFF used or FNAL sent). */
	public const SEQUENCE_FINAL = 'final';

	public const STATUS_ACTIVE = 'active';
	public const STATUS_REVOKED = 'revoked';
	public const STATUS_EXPIRED = 'expired';
}
