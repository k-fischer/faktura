<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\Payment\Sepa\CreditorIdentifier;
use OCA\Faktura\Payment\Sepa\DirectDebitMandate;
use OCA\Faktura\Payment\Sepa\MandateLifecycle;
use OCA\Faktura\Payment\Sepa\TargetCalendar;

/**
 * Direct debit details printed on an invoice of a customer with a usable
 * SEPA mandate. They are frozen into the customer snapshot at finalization
 * ("sepa_direct_debit") and serve as the pre-notification: amount, date,
 * mandate reference and creditor ID (EPC SDD rulebook; 14 days before the
 * collection unless agreed otherwise, so the default payment term fits).
 */
class DirectDebitTerms {
	public function __construct(
		private SepaMandateMapper $mandates,
	) {
	}

	/**
	 * @return ?array{mandate_reference: string, debtor_iban: string, debtor_name: string, scheme: string, creditor_id: string, collection_date: ?string}
	 */
	public function forDocument(Company $company, ?Customer $customer, Document $document): ?array {
		if ($document->getExternal() && $document->getPaymentMeans() !== 'direct_debit') {
			// The customer was not told about a collection on the original, so only if the user asks for it
			return null;
		}
		$creditorId = (string)$company->getSepaCreditorId();
		if ($document->getType() !== 'invoice' || $document->getPaymentMeans() === 'transfer' || $document->getCurrency() !== 'EUR' || $customer === null
			|| (string)$company->getIban() === '' || $creditorId === '' || !CreditorIdentifier::isValid($creditorId)) {
			return null;
		}
		$due = $document->getDueDate() !== null && $document->getDueDate() !== '' ? substr($document->getDueDate(), 0, 10) : null;
		$collection = $due !== null ? TargetCalendar::onOrAfter($due) : null;
		foreach ($this->mandates->findActiveByCustomer($document->getCompanyId(), (int)$customer->getId()) as $mandate) {
			$check = $collection ?? substr((string)$document->getIssueDate(), 0, 10);
			if ($check === '' || MandateLifecycle::isUsableOn(DirectDebitMandate::fromEntity($mandate), $check)) {
				return [
					'mandate_reference' => $mandate->getMandateReference(),
					'debtor_iban' => $mandate->getDebtorIban(),
					'debtor_name' => $mandate->getDebtorName(),
					'scheme' => $mandate->getScheme(),
					'creditor_id' => $creditorId,
					'collection_date' => $collection,
				];
			}
		}
		return null;
	}

}
