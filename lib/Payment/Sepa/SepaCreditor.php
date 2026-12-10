<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use InvalidArgumentException;

/**
 * Creditor (the company collecting) of a pain.008 file. Validated on
 * construction, so a generator never sees an invalid IBAN or creditor id.
 */
final class SepaCreditor {
	public readonly string $iban;
	public readonly ?string $bic;
	public readonly string $creditorId;

	/**
	 * @throws InvalidArgumentException
	 */
	public function __construct(
		public readonly string $name,
		string $iban,
		?string $bic,
		string $creditorId,
	) {
		SepaText::name($name);
		$this->iban = Iban::assertValid($iban);
		$this->bic = ($bic === null || trim($bic) === '') ? null : Bic::assertValid($bic);
		$this->creditorId = CreditorIdentifier::assertValid($creditorId);
	}
}
