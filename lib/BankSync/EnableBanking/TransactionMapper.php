<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync\EnableBanking;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Import\BankTransaction;

/**
 * Turns a transaction of the Enable Banking API (GET
 * /accounts/{uid}/transactions) into a BankTransaction for the import.
 *
 * - Only booked transactions (status BOOK) are taken; pending ones change
 *   or disappear and come again once booked.
 * - transaction_amount.amount is a decimal string without sign; the
 *   direction is credit_debit_indicator (CRDT = money in, DBIT = money
 *   out). Amounts become integer cents.
 * - entry_reference is the bank's reference, stable across sessions, and
 *   becomes the bank reference used for duplicate detection. transaction_id
 *   is not stable across sessions and is not used; without
 *   entry_reference the fingerprint is a hash of date, amount and text.
 */
final class TransactionMapper {
	public const SOURCE = 'enablebanking';

	/**
	 * @param array<string, mixed> $tx
	 * @return ?BankTransaction null if not booked
	 * @throws \InvalidArgumentException unreadable amount or date
	 */
	public static function map(array $tx, ?string $accountIban): ?BankTransaction {
		$status = $tx['status'] ?? 'BOOK';
		if ($status !== 'BOOK') {
			return null;
		}
		$amountData = is_array($tx['transaction_amount'] ?? null) ? $tx['transaction_amount'] : [];
		$currency = strtoupper(trim((string)($amountData['currency'] ?? 'EUR'))) ?: 'EUR';
		$cents = self::cents((string)($amountData['amount'] ?? ''));
		$indicator = $tx['credit_debit_indicator'] ?? null;
		if ($indicator === 'DBIT') {
			$cents = -abs($cents);
		} elseif ($indicator === 'CRDT') {
			$cents = abs($cents);
		}
		$bookingDate = self::date($tx['booking_date'] ?? null) ?? self::date($tx['value_date'] ?? null) ?? self::date($tx['transaction_date'] ?? null);
		if ($bookingDate === null) {
			throw new \InvalidArgumentException('Transaction without booking date');
		}
		$incoming = $cents > 0;
		// The other party: who paid us, or whom we paid
		$party = $incoming ? 'debtor' : 'creditor';
		$name = self::str(is_array($tx[$party] ?? null) ? ($tx[$party]['name'] ?? null) : null);
		$account = is_array($tx[$party . '_account'] ?? null) ? $tx[$party . '_account'] : [];
		$iban = self::str($account['iban'] ?? null);
		$agent = is_array($tx[$party . '_agent'] ?? null) ? $tx[$party . '_agent'] : [];
		$bic = self::str($agent['bic_fi'] ?? null);

		$lines = is_array($tx['remittance_information'] ?? null) ? $tx['remittance_information'] : [];
		$remittance = trim((string)preg_replace('/\s+/u', ' ', implode(' ', array_map('strval', array_filter($lines, 'is_scalar')))));
		$reference = self::str($tx['reference_number'] ?? null);
		$entryReference = self::str($tx['entry_reference'] ?? null);

		return new BankTransaction(
			bookingDate: $bookingDate,
			amount: Money::ofMinor($cents, $currency),
			valueDate: self::date($tx['value_date'] ?? null),
			counterpartyName: $name !== null ? mb_substr($name, 0, 255) : null,
			counterpartyIban: $iban !== null ? strtoupper(str_replace(' ', '', $iban)) : null,
			counterpartyBic: $bic !== null && strlen($bic) <= 11 ? strtoupper($bic) : null,
			remittanceInfo: $remittance !== '' ? $remittance : (string)(self::str($tx['note'] ?? null) ?? ''),
			creditorReference: $reference !== null ? mb_substr($reference, 0, 64) : null,
			endToEndId: null,
			bankReference: $entryReference !== null ? mb_substr($entryReference, 0, 128) : null,
			fee: null,
			source: self::SOURCE,
			accountIban: $accountIban,
		);
	}

	/**
	 * Decimal string ("12.30", "-5", "1234.5") to cents. More than two
	 * decimals are rounded commercially (some banks send "12.300").
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function cents(string $amount): int {
		$amount = trim($amount);
		if (preg_match('/^[+-]?\d+(\.\d+)?$/', $amount) !== 1) {
			throw new \InvalidArgumentException('Invalid amount "' . mb_substr($amount, 0, 30) . '"');
		}
		return Money::of($amount)->getMinor();
	}

	private static function date(mixed $value): ?string {
		if (!is_string($value) || preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $m) !== 1) {
			return null;
		}
		return $m[1];
	}

	private static function str(mixed $value): ?string {
		if (!is_scalar($value)) {
			return null;
		}
		$value = trim((string)$value);
		return $value === '' ? null : $value;
	}
}
