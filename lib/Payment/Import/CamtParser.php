<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;
use OCA\Faktura\Money\Money;

/**
 * Parses ISO 20022 cash management messages as delivered by AT/DE banks:
 *
 * - camt.053 (end-of-day statement, "Kontoauszug"), the main use case
 * - camt.052 (intraday report) and camt.054 (debit/credit notification),
 *   which share the entry structure
 *
 * Message versions .001.02 up to .001.13 are supported by resolving elements
 * relative to the root namespace; the relevant differences between versions
 * (party name under Pty/, status as Sts/Cd, transaction amount location) are
 * handled explicitly.
 *
 * Only booked entries (status BOOK) are returned; pending and informational
 * entries are skipped with a warning, because they may still change.
 *
 * Reversals (RvslInd = true) need no special handling: CdtDbtInd already is
 * the direction of the reversal booking itself (ISO 20022 definition).
 */
final class CamtParser {
	private DOMXPath $xpath;

	public function parse(string $xml): BankStatement {
		if (trim($xml) === '') {
			throw new ImportException('The file is empty.');
		}
		// No external entities, no DTDs: bank files never need them and they
		// would open the door to XXE attacks.
		if (preg_match('/<!DOCTYPE/i', $xml)) {
			throw new ImportException('CAMT files must not contain a DOCTYPE declaration.');
		}
		$doc = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			$ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
			libxml_clear_errors();
		} finally {
			libxml_use_internal_errors($previous);
		}
		// The search above misses other encodings such as UTF-16
		if ($doc->doctype !== null) {
			throw new ImportException('CAMT files must not contain a DOCTYPE declaration.');
		}
		if (!$ok || $doc->documentElement === null) {
			throw new ImportException('The file is not valid XML.');
		}

		$ns = (string)$doc->documentElement->namespaceURI;
		if (!preg_match('/^urn:iso:std:iso:20022:tech:xsd:camt\.05[234]\.001\.\d{2}$/', $ns)) {
			throw new ImportException('Not a CAMT.052/053/054 file (namespace "%1$s").', [$ns]);
		}
		$this->xpath = new DOMXPath($doc);
		$this->xpath->registerNamespace('c', $ns);

		$reports = $this->xpath->query('/c:Document/*/c:Stmt | /c:Document/*/c:Rpt | /c:Document/*/c:Ntfctn');
		if ($reports === false || $reports->length === 0) {
			throw new ImportException('The CAMT file contains no statement.');
		}

		$transactions = [];
		$warnings = [];
		$accountIban = null;
		$opening = null;
		$closing = null;
		foreach ($reports as $report) {
			/** @var DOMElement $report */
			$iban = $this->text('c:Acct/c:Id/c:IBAN', $report);
			$accountIban ??= $iban;
			$opening ??= $this->balance($report, ['OPBD', 'PRCD']);
			$closing = $this->balance($report, ['CLBD']) ?? $closing;

			foreach ($this->nodes('c:Ntry', $report) as $entry) {
				$status = strtoupper(trim((string)$this->text('c:Sts', $entry)));
				if ($status !== 'BOOK') {
					$warnings[] = new ImportMessage('Skipped entry with status %1$s (%2$s).', [$status ?: 'unknown', $this->text('c:Amt', $entry) ?? '?']);
					continue;
				}
				foreach ($this->entryTransactions($entry, $warnings) as $tx) {
					$transactions[] = $tx->withAccountIban($iban);
				}
			}
		}

		return new BankStatement($transactions, $accountIban, $opening, $closing, $warnings);
	}

	/**
	 * One entry may be a batch booking with several transaction details
	 * (e.g. a collective SEPA credit). Each detail with its own amount
	 * becomes its own transaction, so that each can be matched separately.
	 *
	 * @param list<ImportMessage> $warnings
	 * @return list<BankTransaction>
	 */
	private function entryTransactions(DOMElement $entry, array &$warnings): array {
		$entryAmount = $this->amount($entry);
		$entrySign = $this->text('c:CdtDbtInd', $entry);
		$bookingDate = $this->date('c:BookgDt', $entry);
		$valueDate = $this->date('c:ValDt', $entry);
		if ($entryAmount === null || $bookingDate === null) {
			$warnings[] = new ImportMessage('Skipped an entry without amount or booking date.');
			return [];
		}
		$entryRef = $this->text('c:AcctSvcrRef', $entry);
		$additional = $this->text('c:AddtlNtryInf', $entry);
		$details = $this->nodes('c:NtryDtls/c:TxDtls', $entry);

		$base = [
			'bookingDate' => $bookingDate,
			'valueDate' => $valueDate,
			'bankReference' => $entryRef,
		];

		if (count($details) === 0) {
			return [new BankTransaction(
				bookingDate: $bookingDate,
				amount: $this->signed($entryAmount, $entrySign),
				valueDate: $valueDate,
				remittanceInfo: $additional ?? '',
				bankReference: $entryRef,
				source: 'camt053',
			)];
		}

		$batch = count($details) > 1;
		$result = [];
		foreach ($details as $i => $tx) {
			$amount = $batch ? $this->transactionAmount($tx) : $entryAmount;
			if ($amount === null) {
				// Batch without per-transaction amounts: keep the entry as a whole.
				$warnings[] = new ImportMessage('Batch booking %1$s has no amounts per transaction and was imported as one transaction.', [$entryRef ?? $bookingDate]);
				return [$this->detailTransaction($details[0], $entryAmount, $entrySign, $base, $additional, $details)];
			}
			$sign = $this->text('c:CdtDbtInd', $tx) ?? $entrySign;
			$ref = $batch && $entryRef !== null ? $entryRef . '/' . ($i + 1) : $entryRef;
			$result[] = $this->detailTransaction($tx, $amount, $sign, ['bankReference' => $this->text('c:Refs/c:AcctSvcrRef', $tx) ?? $ref] + $base, $additional, [$tx]);
		}
		return $result;
	}

	/**
	 * @param array{bookingDate: string, valueDate: ?string, bankReference: ?string} $base
	 * @param list<DOMElement> $remittanceSources
	 */
	private function detailTransaction(DOMElement $tx, Money $amount, ?string $sign, array $base, ?string $additional, array $remittanceSources): BankTransaction {
		$signed = $this->signed($amount, $sign);
		// For money coming in, the counterparty is the debtor, otherwise the creditor.
		$party = $signed->getMinor() >= 0 ? 'Dbtr' : 'Cdtr';
		$name = $this->text("c:RltdPties/c:$party/c:Nm | c:RltdPties/c:$party/c:Pty/c:Nm", $tx)
			?? $this->text("c:RltdPties/c:Ultmt$party/c:Nm | c:RltdPties/c:Ultmt$party/c:Pty/c:Nm", $tx);
		$iban = $this->text("c:RltdPties/c:{$party}Acct/c:Id/c:IBAN", $tx);
		$bic = $this->text("c:RltdAgts/c:{$party}Agt/c:FinInstnId/c:BIC | c:RltdAgts/c:{$party}Agt/c:FinInstnId/c:BICFI", $tx);

		$lines = [];
		$creditorRef = null;
		foreach ($remittanceSources as $source) {
			foreach ($this->nodes('c:RmtInf/c:Ustrd', $source) as $line) {
				$lines[] = trim($line->textContent);
			}
			$creditorRef ??= $this->text('c:RmtInf/c:Strd/c:CdtrRefInf/c:Ref', $source);
		}
		$remittance = trim(implode(' ', array_filter($lines, static fn (string $l) => $l !== '')));
		if ($remittance === '' && $additional !== null) {
			$remittance = $additional;
		}

		$endToEnd = $this->text('c:Refs/c:EndToEndId', $tx);
		if ($endToEnd !== null && strtoupper($endToEnd) === 'NOTPROVIDED') {
			$endToEnd = null;
		}

		$reason = $this->text('c:RtrInf/c:Rsn/c:Cd', $tx) ?? $this->text('c:RtrInf/c:Rsn/c:Prtry', $tx);

		return new BankTransaction(
			bookingDate: $base['bookingDate'],
			amount: $signed,
			valueDate: $base['valueDate'],
			counterpartyName: $name,
			counterpartyIban: $iban !== null ? strtoupper(str_replace(' ', '', $iban)) : null,
			counterpartyBic: $bic,
			remittanceInfo: $remittance,
			creditorReference: $creditorRef,
			endToEndId: $endToEnd,
			bankReference: $base['bankReference'],
			fee: $this->charges($tx, $amount->getCurrency()),
			source: 'camt053',
			returnReason: $reason !== null ? strtoupper($reason) : null,
		);
	}

	/**
	 * Charges reported for the transaction (Chrgs/Rcrd/Amt since .001.04,
	 * Chrgs/Amt in .001.02), as a negative amount; null when none are given.
	 */
	private function charges(DOMElement $tx, string $currency): ?Money {
		$total = null;
		foreach ($this->nodes('c:Chrgs/c:Rcrd/c:Amt | c:Chrgs/c:Amt', $tx) as $amt) {
			$money = $this->money($amt);
			if ($money->getCurrency() !== $currency) {
				continue;
			}
			$total = ($total ?? Money::zero($currency))->minus($money->isNegative() ? $money->negated() : $money);
		}
		return $total !== null && !$total->isZero() ? $total : null;
	}

	/** Transaction amount: TxDtls/Amt (since .001.04) or TxDtls/AmtDtls/TxAmt/Amt (.001.02). */
	private function transactionAmount(DOMElement $tx): ?Money {
		foreach (['c:Amt', 'c:AmtDtls/c:TxAmt/c:Amt', 'c:AmtDtls/c:InstdAmt/c:Amt'] as $path) {
			$node = $this->nodes($path, $tx)[0] ?? null;
			if ($node !== null) {
				return $this->money($node);
			}
		}
		return null;
	}

	private function amount(DOMElement $context): ?Money {
		$node = $this->nodes('c:Amt', $context)[0] ?? null;
		return $node === null ? null : $this->money($node);
	}

	private function money(DOMElement $amt): Money {
		$value = trim($amt->textContent);
		if (!preg_match('/^\d+(\.\d+)?$/', $value)) {
			throw new ImportException('Invalid amount "%1$s" in CAMT file.', [$value]);
		}
		try {
			return Money::of($value, $amt->getAttribute('Ccy') ?: 'EUR');
		} catch (InvalidArgumentException $e) {
			throw new ImportException('%1$s', [$e->getMessage()], $e);
		}
	}

	private function signed(Money $amount, ?string $indicator): Money {
		return strtoupper((string)$indicator) === 'DBIT' ? $amount->negated() : $amount;
	}

	/** @param list<string> $codes */
	private function balance(DOMElement $report, array $codes): ?Money {
		foreach ($this->nodes('c:Bal', $report) as $bal) {
			$code = $this->text('c:Tp/c:CdOrPrtry/c:Cd', $bal);
			if ($code !== null && in_array($code, $codes, true)) {
				$amount = $this->amount($bal);
				return $amount === null ? null : $this->signed($amount, $this->text('c:CdtDbtInd', $bal));
			}
		}
		return null;
	}

	/** Date of a DateAndDateTimeChoice element (Dt or DtTm). */
	private function date(string $path, DOMElement $context): ?string {
		$value = $this->text("$path/c:Dt | $path/c:DtTm", $context);
		if ($value === null || !preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
			return null;
		}
		return substr($value, 0, 10);
	}

	private function text(string $path, DOMNode $context): ?string {
		$node = $this->nodes($path, $context)[0] ?? null;
		if ($node === null) {
			return null;
		}
		$value = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
		return $value === '' ? null : $value;
	}

	/** @return list<DOMElement> */
	private function nodes(string $path, DOMNode $context): array {
		$result = [];
		foreach ($this->xpath->query($path, $context) ?: [] as $node) {
			if ($node instanceof DOMElement) {
				$result[] = $node;
			}
		}
		return $result;
	}
}
