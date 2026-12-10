<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use OCA\Faktura\Money\Money;

/**
 * One collection in a pain.008 file (DrctDbtTxInf).
 */
final class DirectDebitItem {
	/**
	 * @param string $endToEndId Max. 35 characters, returned to the creditor on returns/refunds
	 * @param string $remittanceInfo Unstructured remittance information, usually the invoice number
	 * @param ?SequenceType $sequenceType null = derived from the mandate (MandateLifecycle::nextSequenceType())
	 * @param ?string $collectionDate "Y-m-d"; null = collection date of the file
	 */
	public function __construct(
		public readonly DirectDebitMandate $mandate,
		public readonly Money $amount,
		public readonly string $endToEndId,
		public readonly string $remittanceInfo,
		public readonly ?SequenceType $sequenceType = null,
		public readonly ?string $collectionDate = null,
		public readonly ?PostalAddress $debtorAddress = null,
	) {
	}
}
