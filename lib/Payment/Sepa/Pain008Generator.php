<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use OCA\Faktura\Money\Money;

/**
 * Writes SEPA direct debit initiation files (pain.008, customer to bank).
 *
 * Version: pain.008.001.08 by default (EPC implementation guidelines since
 * November 2023). pain.008.001.02 is still accepted by some AT/DE banks and
 * can be selected via Pain008Version::V02; German banks accept it after
 * November 2026 only by individual agreement.
 *
 * Grouping: SeqTp, LclInstrm (scheme) and ReqdColltnDt exist only at PmtInf
 * level, so one PmtInf block is written per (collection date, scheme,
 * sequence type). NbOfTxs and CtrlSum are computed from integer cents.
 *
 * Rejected (SepaValidationException): no items, currency other than EUR,
 * amount <= 0 or above 999,999,999.99, revoked / expired / used-up mandate,
 * invalid IBAN or BIC, invalid identifiers (MsgId, EndToEndId, mandate
 * reference), duplicate EndToEndId, OOFF with a recurrent mandate (or vice
 * versa), collection date before the creation date, and accounts in non-EEA
 * SEPA countries without BIC and debtor address (EPC requirement).
 *
 * Not covered: amendments of the creditor name, structured creditor reference
 * (RF), ultimate creditor/debtor, lead-time / TARGET2 calendar checks. The
 * caller must choose a collection date at least one TARGET2 business day
 * after the file reaches the creditor bank (D-1, plus the bank's own cut-off,
 * often earlier) and must have sent the debtor a pre-notification (14
 * calendar days before the due date unless a shorter period was agreed,
 * e.g. in the terms or on the invoice).
 *
 * Implementation notes: the Nextcloud app "Vereinsbuchhaltung"
 * (https://github.com/AndiMb/nc_vereinsbuchhaltung, AGPL-3.0,
 * lib/Service/Sepa/PainXmlBuilder.php, pain.008.001.02 only) was consulted
 * for comparison; no code was copied from it. Its text transliteration was
 * adapted in SepaText (see the provenance note there).
 */
final class Pain008Generator {
	/** EPC maximum for a single SDD amount: 999,999,999.99 EUR */
	private const MAX_AMOUNT_MINOR = 99_999_999_999;

	public function __construct(
		private readonly Pain008Version $version = Pain008Version::V08,
		private readonly bool $useRecurringForFirst = false,
	) {
	}

	/**
	 * @param string $messageId Unique per creditor (banks reject duplicates), max. 35 characters
	 * @param string $collectionDate Default requested collection date "Y-m-d"
	 * @param list<DirectDebitItem> $items
	 * @param ?DateTimeImmutable $createdAt CreDtTm; defaults to now (pass a value for reproducible output)
	 * @throws SepaValidationException
	 */
	public function generate(
		SepaCreditor $creditor,
		string $messageId,
		string $collectionDate,
		array $items,
		?DateTimeImmutable $createdAt = null,
	): string {
		$createdAt ??= new DateTimeImmutable();
		$this->validateIdentifier($messageId, 'MsgId');
		if ($items === []) {
			throw new SepaValidationException('A direct debit file needs at least one item');
		}
		$collectionDate = $this->validateDate($collectionDate, 'collection date');

		$groups = $this->group($items, $collectionDate, $createdAt);

		$doc = new DOMDocument('1.0', 'UTF-8');
		$doc->formatOutput = true;
		$root = $doc->createElementNS($this->version->namespaceUri(), 'Document');
		$doc->appendChild($root);
		$init = $this->el($doc, $root, 'CstmrDrctDbtInitn');

		$all = array_merge(...array_column($groups, 'items'));
		$grpHdr = $this->el($doc, $init, 'GrpHdr');
		$this->el($doc, $grpHdr, 'MsgId', $messageId);
		$this->el($doc, $grpHdr, 'CreDtTm', $createdAt->format('Y-m-d\TH:i:s'));
		$this->el($doc, $grpHdr, 'NbOfTxs', (string)count($all));
		$this->el($doc, $grpHdr, 'CtrlSum', $this->sum($all)->toDecimalString());
		$initgPty = $this->el($doc, $grpHdr, 'InitgPty');
		$this->el($doc, $initgPty, 'Nm', SepaText::name($creditor->name));

		foreach ($groups as $index => $group) {
			$this->writePaymentInfo($doc, $init, $creditor, $messageId, $index + 1, $group);
		}

		return (string)$doc->saveXML();
	}

	/**
	 * Validates all items and groups them by collection date, scheme and
	 * sequence type, in a stable order.
	 *
	 * @param list<DirectDebitItem> $items
	 * @return list<array{date: string, scheme: Scheme, sequenceType: SequenceType, items: list<array{item: DirectDebitItem, iban: string, bic: ?string}>}>
	 */
	private function group(array $items, string $defaultDate, DateTimeImmutable $createdAt): array {
		$groups = [];
		$endToEndIds = [];
		foreach ($items as $item) {
			$e2e = $item->endToEndId;
			$this->validateIdentifier($e2e, 'EndToEndId');
			if (isset($endToEndIds[$e2e])) {
				throw new SepaValidationException('Duplicate EndToEndId in file: ' . $e2e);
			}
			$endToEndIds[$e2e] = true;
			$mandate = $item->mandate;

			$this->validateAmount($item->amount, $e2e);
			$this->validateIdentifier($mandate->reference, 'mandate reference', $e2e);
			if ($mandate->amendedFromReference !== null) {
				$this->validateIdentifier($mandate->amendedFromReference, 'original mandate reference', $e2e);
			}
			if ($mandate->amendedFromCreditorId !== null && !CreditorIdentifier::isValid($mandate->amendedFromCreditorId)) {
				throw new SepaValidationException(sprintf('[%s] Invalid original creditor identifier', $e2e));
			}

			$date = $item->collectionDate === null ? $defaultDate : $this->validateDate($item->collectionDate, 'collection date', $e2e);
			if ($date < $createdAt->format('Y-m-d')) {
				throw new SepaValidationException(sprintf('[%s] Collection date %s is in the past', $e2e, $date));
			}
			$this->validateDate($mandate->signedOn, 'mandate signature date', $e2e);
			if ($mandate->lastUsedOn !== null) {
				$this->validateDate($mandate->lastUsedOn, 'mandate last use date', $e2e);
			}
			$reason = MandateLifecycle::unusableReason($mandate, $date);
			if ($reason !== null) {
				throw new SepaValidationException(sprintf('[%s] Mandate %s cannot be used: %s', $e2e, $mandate->reference, $reason));
			}

			$sequenceType = $item->sequenceType
				?? MandateLifecycle::nextSequenceType($mandate->mandateType, $mandate->sequenceState, $this->useRecurringForFirst);
			if (!MandateLifecycle::isSequenceTypeAllowed($mandate->mandateType, $sequenceType)) {
				throw new SepaValidationException(sprintf(
					'[%s] Sequence type %s does not match mandate type %s', $e2e, $sequenceType->value, $mandate->mandateType,
				));
			}

			[$iban, $bic] = $this->validateDebtorAccount($item, $e2e);
			try {
				SepaText::name($mandate->debtorName);
			} catch (InvalidArgumentException $e) {
				throw new SepaValidationException('[' . $e2e . '] ' . $e->getMessage(), 0, $e);
			}

			$key = $date . '|' . $mandate->scheme->sortOrder() . '|' . $sequenceType->sortOrder();
			$groups[$key] ??= ['date' => $date, 'scheme' => $mandate->scheme, 'sequenceType' => $sequenceType, 'items' => []];
			$groups[$key]['items'][] = ['item' => $item, 'iban' => $iban, 'bic' => $bic];
		}
		ksort($groups, SORT_STRING);
		return array_values($groups);
	}

	/**
	 * @param array{date: string, scheme: Scheme, sequenceType: SequenceType, items: list<array{item: DirectDebitItem, iban: string, bic: ?string}>} $group
	 */
	private function writePaymentInfo(DOMDocument $doc, DOMElement $parent, SepaCreditor $creditor, string $messageId, int $number, array $group): void {
		$pmtInf = $this->el($doc, $parent, 'PmtInf');
		$suffix = '-' . $number;
		$this->el($doc, $pmtInf, 'PmtInfId', rtrim(substr($messageId, 0, SepaText::MAX_ID - strlen($suffix)), '/') . $suffix);
		$this->el($doc, $pmtInf, 'PmtMtd', 'DD');
		$this->el($doc, $pmtInf, 'BtchBookg', 'true');
		$this->el($doc, $pmtInf, 'NbOfTxs', (string)count($group['items']));
		$this->el($doc, $pmtInf, 'CtrlSum', $this->sum($group['items'])->toDecimalString());

		$pmtTpInf = $this->el($doc, $pmtInf, 'PmtTpInf');
		$this->el($doc, $this->el($doc, $pmtTpInf, 'SvcLvl'), 'Cd', 'SEPA');
		$this->el($doc, $this->el($doc, $pmtTpInf, 'LclInstrm'), 'Cd', $group['scheme']->value);
		$this->el($doc, $pmtTpInf, 'SeqTp', $group['sequenceType']->value);

		$this->el($doc, $pmtInf, 'ReqdColltnDt', $group['date']);
		$this->el($doc, $this->el($doc, $pmtInf, 'Cdtr'), 'Nm', SepaText::name($creditor->name));
		$this->writeAccount($doc, $pmtInf, 'CdtrAcct', $creditor->iban);
		$this->writeAgent($doc, $pmtInf, 'CdtrAgt', $creditor->bic);
		// Shared charges; the only value allowed in SEPA
		$this->el($doc, $pmtInf, 'ChrgBr', 'SLEV');

		$othr = $this->el($doc, $this->el($doc, $this->el($doc, $this->el($doc, $pmtInf, 'CdtrSchmeId'), 'Id'), 'PrvtId'), 'Othr');
		$this->el($doc, $othr, 'Id', $creditor->creditorId);
		$this->el($doc, $this->el($doc, $othr, 'SchmeNm'), 'Prtry', 'SEPA');

		foreach ($group['items'] as $entry) {
			$this->writeTransaction($doc, $pmtInf, $entry['item'], $entry['iban'], $entry['bic'], $creditor->creditorId);
		}
	}

	private function writeTransaction(DOMDocument $doc, DOMElement $pmtInf, DirectDebitItem $item, string $iban, ?string $bic, string $creditorId): void {
		$tx = $this->el($doc, $pmtInf, 'DrctDbtTxInf');
		$this->el($doc, $this->el($doc, $tx, 'PmtId'), 'EndToEndId', $item->endToEndId);
		$this->el($doc, $tx, 'InstdAmt', $item->amount->toDecimalString())->setAttribute('Ccy', 'EUR');

		$mndt = $this->el($doc, $this->el($doc, $tx, 'DrctDbtTx'), 'MndtRltdInf');
		$this->el($doc, $mndt, 'MndtId', $item->mandate->reference);
		$this->el($doc, $mndt, 'DtOfSgntr', $item->mandate->signedOn);
		$this->writeAmendment($doc, $mndt, $item->mandate, $iban, $bic, $creditorId);

		$this->writeAgent($doc, $tx, 'DbtrAgt', $bic);

		$dbtr = $this->el($doc, $tx, 'Dbtr');
		$this->el($doc, $dbtr, 'Nm', SepaText::name($item->mandate->debtorName));
		if ($item->debtorAddress !== null) {
			$this->writeAddress($doc, $dbtr, $item->debtorAddress);
		}
		$this->writeAccount($doc, $tx, 'DbtrAcct', $iban);

		$remittance = SepaText::remittance($item->remittanceInfo);
		if ($remittance !== '') {
			$this->el($doc, $this->el($doc, $tx, 'RmtInf'), 'Ustrd', $remittance);
		}
	}

	/**
	 * Mandate amendment (EPC implementation guidelines, AT-18/AT-19/AT-24):
	 * changed reference -> original mandate ID; changed creditor identifier ->
	 * original creditor scheme ID; changed debtor account of a used mandate:
	 * same bank -> original IBAN, other bank -> original debtor agent "SMNDA".
	 */
	private function writeAmendment(DOMDocument $doc, DOMElement $mndt, DirectDebitMandate $mandate, string $iban, ?string $bic, string $creditorId): void {
		$original = $mandate->amendedFromIban;
		$ibanChanged = $original !== null && $original !== $iban;
		$originalReference = $mandate->amendedFromReference !== $mandate->reference ? $mandate->amendedFromReference : null;
		$originalCreditorId = $mandate->amendedFromCreditorId !== null && CreditorIdentifier::normalize($mandate->amendedFromCreditorId) !== CreditorIdentifier::normalize($creditorId)
			? CreditorIdentifier::normalize($mandate->amendedFromCreditorId) : null;
		if (!$ibanChanged && $originalReference === null && $originalCreditorId === null) {
			return;
		}
		$this->el($doc, $mndt, 'AmdmntInd', 'true');
		$details = $this->el($doc, $mndt, 'AmdmntInfDtls');
		if ($originalReference !== null) {
			$this->el($doc, $details, 'OrgnlMndtId', $originalReference);
		}
		if ($originalCreditorId !== null) {
			$othr = $this->el($doc, $this->el($doc, $this->el($doc, $this->el($doc, $details, 'OrgnlCdtrSchmeId'), 'Id'), 'PrvtId'), 'Othr');
			$this->el($doc, $othr, 'Id', $originalCreditorId);
			$this->el($doc, $this->el($doc, $othr, 'SchmeNm'), 'Prtry', 'SEPA');
		}
		if (!$ibanChanged) {
			return;
		}
		if (Iban::sameBank($original, $mandate->amendedFromBic, $iban, $bic)) {
			$this->writeAccount($doc, $details, 'OrgnlDbtrAcct', $original);
		} else {
			$this->el($doc, $this->el($doc, $this->el($doc, $this->el($doc, $details, 'OrgnlDbtrAgt'), 'FinInstnId'), 'Othr'), 'Id', 'SMNDA');
		}
	}

	private function writeAccount(DOMDocument $doc, DOMElement $parent, string $name, string $iban): void {
		$this->el($doc, $this->el($doc, $this->el($doc, $parent, $name), 'Id'), 'IBAN', $iban);
	}

	/** Without BIC: Othr/Id "NOTPROVIDED" (IBAN-only, EPC implementation guidelines). */
	private function writeAgent(DOMDocument $doc, DOMElement $parent, string $name, ?string $bic): void {
		$finInstnId = $this->el($doc, $this->el($doc, $parent, $name), 'FinInstnId');
		if ($bic !== null) {
			$this->el($doc, $finInstnId, $this->version->bicElement(), $bic);
		} else {
			$this->el($doc, $this->el($doc, $finInstnId, 'Othr'), 'Id', 'NOTPROVIDED');
		}
	}

	/** Element order is the same in PostalAddress6 (.02) and PostalAddress24 (.08). */
	private function writeAddress(DOMDocument $doc, DOMElement $parent, PostalAddress $address): void {
		$adr = $this->el($doc, $parent, 'PstlAdr');
		if ($address->street !== null && ($street = SepaText::convert($address->street, 70)) !== '') {
			$this->el($doc, $adr, 'StrtNm', $street);
		}
		if ($address->postalCode !== null && ($postalCode = SepaText::convert($address->postalCode, 16)) !== '') {
			$this->el($doc, $adr, 'PstCd', $postalCode);
		}
		$this->el($doc, $adr, 'TwnNm', SepaText::name(SepaText::convert($address->town, 35)));
		$this->el($doc, $adr, 'Ctry', $address->countryCode);
	}

	/**
	 * @return array{0: string, 1: ?string} normalized IBAN and BIC
	 */
	private function validateDebtorAccount(DirectDebitItem $item, string $e2e): array {
		$mandate = $item->mandate;
		if (!Iban::isValid($mandate->debtorIban)) {
			throw new SepaValidationException(sprintf('[%s] Invalid debtor IBAN: %s', $e2e, $mandate->debtorIban));
		}
		$iban = Iban::normalize($mandate->debtorIban);
		$bic = null;
		if ($mandate->debtorBic !== null && trim($mandate->debtorBic) !== '') {
			$bic = Bic::normalize($mandate->debtorBic);
			$valid = $this->version === Pain008Version::V02 ? Bic::isValidFor2009Schema($bic) : Bic::isValid($bic);
			if (!$valid) {
				throw new SepaValidationException(sprintf('[%s] Invalid debtor BIC: %s', $e2e, $mandate->debtorBic));
			}
		}
		if (Iban::isOutsideEea($iban)) {
			if ($bic === null) {
				throw new SepaValidationException(sprintf('[%s] BIC is required for debtor accounts outside the EEA (%s)', $e2e, Iban::countryCode($iban)));
			}
			if ($item->debtorAddress === null) {
				throw new SepaValidationException(sprintf('[%s] Debtor address is required for debtor accounts outside the EEA (%s)', $e2e, Iban::countryCode($iban)));
			}
		}
		return [$iban, $bic];
	}

	private function validateAmount(Money $amount, string $e2e): void {
		if ($amount->getCurrency() !== 'EUR') {
			throw new SepaValidationException(sprintf('[%s] SEPA direct debits must be in EUR, got %s', $e2e, $amount->getCurrency()));
		}
		if ($amount->getMinor() <= 0) {
			throw new SepaValidationException(sprintf('[%s] Amount must be positive, got %s', $e2e, $amount->toDecimalString()));
		}
		if ($amount->getMinor() > self::MAX_AMOUNT_MINOR) {
			throw new SepaValidationException(sprintf('[%s] Amount exceeds 999999999.99 EUR', $e2e));
		}
	}

	private function validateIdentifier(string $value, string $field, ?string $e2e = null): void {
		try {
			SepaText::assertIdentifier($value, $field);
		} catch (InvalidArgumentException $e) {
			throw new SepaValidationException(($e2e === null ? '' : '[' . $e2e . '] ') . $e->getMessage(), 0, $e);
		}
	}

	private function validateDate(string $date, string $field, ?string $e2e = null): string {
		try {
			return MandateLifecycle::parseDate($date)->format('Y-m-d');
		} catch (InvalidArgumentException $e) {
			throw new SepaValidationException(($e2e === null ? '' : '[' . $e2e . '] ') . 'Invalid ' . $field . ': ' . $date, 0, $e);
		}
	}

	/**
	 * @param list<array{item: DirectDebitItem, iban: string, bic: ?string}> $entries
	 */
	private function sum(array $entries): Money {
		$total = Money::zero('EUR');
		foreach ($entries as $entry) {
			$total = $total->plus($entry['item']->amount);
		}
		return $total;
	}

	/**
	 * Creates an element with a text node (never createElement($name, $value),
	 * which interprets entities in the value).
	 */
	private function el(DOMDocument $doc, DOMElement $parent, string $name, ?string $value = null): DOMElement {
		$element = $doc->createElementNS($this->version->namespaceUri(), $name);
		if ($value !== null) {
			$element->appendChild($doc->createTextNode($value));
		}
		$parent->appendChild($element);
		return $element;
	}
}
