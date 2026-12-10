<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use OCA\Faktura\Db\SepaMandate;

/**
 * Mandate data needed to collect, decoupled from the database entity so the
 * generator and lifecycle rules stay pure and testable.
 */
final class DirectDebitMandate {
	/**
	 * @param string $signedOn "Y-m-d"
	 * @param string $mandateType MandateState::TYPE_*
	 * @param string $sequenceState MandateState::SEQUENCE_*
	 * @param ?string $lastUsedOn "Y-m-d", due date of the last presented collection
	 * @param string $status MandateState::STATUS_*
	 */
	public function __construct(
		public readonly string $reference,
		public readonly string $signedOn,
		public readonly string $debtorName,
		public readonly string $debtorIban,
		public readonly ?string $debtorBic = null,
		public readonly Scheme $scheme = Scheme::Core,
		public readonly string $mandateType = MandateState::TYPE_RECURRING,
		public readonly string $sequenceState = MandateState::SEQUENCE_FIRST,
		public readonly ?string $lastUsedOn = null,
		public readonly string $status = MandateState::STATUS_ACTIVE,
		/** Pending amendment: the debtor's account before the change */
		public readonly ?string $amendedFromIban = null,
		public readonly ?string $amendedFromBic = null,
		/** Pending amendment: the mandate reference before the change */
		public readonly ?string $amendedFromReference = null,
		/** Pending amendment: the creditor identifier before the change */
		public readonly ?string $amendedFromCreditorId = null,
	) {
	}

	public static function fromEntity(SepaMandate $mandate): self {
		return new self(
			reference: $mandate->getMandateReference(),
			signedOn: substr($mandate->getSignedOn(), 0, 10),
			debtorName: $mandate->getDebtorName(),
			debtorIban: $mandate->getDebtorIban(),
			debtorBic: $mandate->getDebtorBic(),
			scheme: Scheme::from($mandate->getScheme()),
			mandateType: $mandate->getMandateType(),
			sequenceState: $mandate->getSequenceState(),
			lastUsedOn: $mandate->getLastUsedOn() === null ? null : substr($mandate->getLastUsedOn(), 0, 10),
			status: $mandate->getStatus(),
			amendedFromIban: $mandate->getAmendedFromIban(),
			amendedFromBic: $mandate->getAmendedFromBic(),
			amendedFromReference: $mandate->getAmendedFromReference(),
			amendedFromCreditorId: $mandate->getAmendedFromCreditorId(),
		);
	}
}
