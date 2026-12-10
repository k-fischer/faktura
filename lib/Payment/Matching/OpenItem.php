<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Matching;

use InvalidArgumentException;
use OCA\Faktura\Money\Money;

/**
 * A finalized document that is not (fully) paid yet, as seen by the matcher.
 *
 * Invoices are paid by incoming money, correction documents (stored with
 * positive amounts, type 381) are paid out to the customer, so they match
 * outgoing transactions.
 */
final class OpenItem {
	public const TYPE_INVOICE = 'invoice';
	public const TYPE_CREDIT_NOTE = 'credit_note';

	/**
	 * @param list<string> $customerNames customer name, contact name, known alternative spellings
	 * @param list<string> $customerIbans IBANs this customer paid from before or has on file
	 */
	public function __construct(
		public readonly int $documentId,
		public readonly string $documentNumber,
		public readonly Money $openAmount,
		public readonly string $type = self::TYPE_INVOICE,
		public readonly array $customerNames = [],
		public readonly array $customerIbans = [],
		public readonly ?string $dueDate = null,
	) {
		if ($openAmount->getMinor() <= 0) {
			throw new InvalidArgumentException('The open amount must be positive.');
		}
		if (!in_array($type, [self::TYPE_INVOICE, self::TYPE_CREDIT_NOTE], true)) {
			throw new InvalidArgumentException('Unknown document type: ' . $type);
		}
	}

	public function expectsIncoming(): bool {
		return $this->type === self::TYPE_INVOICE;
	}
}
