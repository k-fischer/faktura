<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

/**
 * Describes how to read a bank's CSV export. Stored per bank account as JSON
 * (toArray / fromArray), so the user configures it once in the UI.
 *
 * Columns are referenced by header name (case insensitive) or by zero based
 * index. A field may list several columns, which are joined with a space
 * (useful for banks that split the remittance text over several columns).
 *
 * Amount: either one signed column "amount", or two columns "credit" and
 * "debit" (debit values are treated as outgoing regardless of their sign).
 *
 * Counterparty name: either "counterpartyName", or (for banks such as DKB
 * that have one column for the payer and one for the payee, one of which is
 * the account holder) "debtorName" and "creditorName": the debtor is used for
 * money coming in, the creditor for money going out.
 *
 * Status: with "includeStatuses" only rows with one of these values in the
 * status column are imported, with "excludeStatuses" rows with one of these
 * values are skipped silently (pending bookings, balance lines). The status
 * column may be the booking date column itself (e.g. "offen" at comdirect).
 */
final class CsvColumnMapping {
	public const FIELDS = [
		'bookingDate', 'valueDate', 'amount', 'credit', 'debit', 'currency',
		'counterpartyName', 'debtorName', 'creditorName', 'counterpartyIban', 'counterpartyBic',
		'remittance', 'creditorReference', 'endToEndId', 'bankReference', 'fee', 'status',
	];

	/** English field names for messages (translated like the labels in src/bank.js). */
	public const LABELS = [
		'bookingDate' => 'Booking date', 'valueDate' => 'Value date', 'amount' => 'Amount (signed)',
		'credit' => 'Credit (money in)', 'debit' => 'Debit (money out)', 'currency' => 'Currency',
		'counterpartyName' => 'Payer / payee', 'debtorName' => 'Payer (for money in)',
		'creditorName' => 'Payee (for money out)', 'counterpartyIban' => 'IBAN of payer / payee',
		'counterpartyBic' => 'BIC of payer / payee', 'remittance' => 'Payment reference',
		'creditorReference' => 'Creditor reference', 'endToEndId' => 'End-to-end reference',
		'bankReference' => 'Bank reference', 'fee' => 'Bank fee', 'status' => 'Status',
	];

	/**
	 * @param array<string, string|int|list<string|int>> $columns field => column(s)
	 * @param list<string> $includeStatuses if a status column is mapped, only rows with one of these values are imported
	 * @param list<string> $excludeStatuses if a status column is mapped, rows with one of these values are skipped
	 */
	public function __construct(
		public readonly array $columns,
		public readonly string $delimiter = ';',
		public readonly string $enclosure = '"',
		/** Source encoding, e.g. UTF-8, Windows-1252, ISO-8859-15. */
		public readonly string $encoding = 'UTF-8',
		/** Lines before the header (account info lines some banks put on top). */
		public readonly int $skipLines = 0,
		public readonly bool $hasHeader = true,
		/** PHP date format, e.g. d.m.Y or Y-m-d. */
		public readonly string $dateFormat = 'd.m.Y',
		public readonly string $decimalSeparator = ',',
		public readonly string $thousandsSeparator = '.',
		public readonly string $defaultCurrency = 'EUR',
		public readonly array $includeStatuses = [],
		public readonly array $excludeStatuses = [],
	) {
		foreach (array_keys($columns) as $field) {
			if (!in_array($field, self::FIELDS, true)) {
				throw new InvalidValueException('Unknown CSV field: %1$s', [(string)$field]);
			}
		}
		if (!isset($columns['bookingDate'])) {
			throw new InvalidValueException('The booking date column must be mapped.');
		}
		if (!isset($columns['amount']) && !(isset($columns['credit']) && isset($columns['debit']))) {
			throw new InvalidValueException('Map either an amount column or both credit and debit columns.');
		}
		if (strlen($delimiter) !== 1 || strlen($enclosure) !== 1) {
			throw new InvalidValueException('Delimiter and enclosure must be single characters.');
		}
		if ($decimalSeparator === $thousandsSeparator || !in_array($decimalSeparator, [',', '.'], true)) {
			throw new InvalidValueException('Invalid decimal / thousands separator.');
		}
		if (!$hasHeader) {
			foreach ($columns as $refs) {
				foreach ((array)$refs as $ref) {
					if (!is_int($ref)) {
						throw new InvalidValueException('Without a header row columns must be referenced by index.');
					}
				}
			}
		}
	}

	/** @param array<string, mixed> $data */
	public static function fromArray(array $data): self {
		return new self(
			columns: (array)($data['columns'] ?? []),
			delimiter: (string)($data['delimiter'] ?? ';'),
			enclosure: (string)($data['enclosure'] ?? '"'),
			encoding: (string)($data['encoding'] ?? 'UTF-8'),
			skipLines: (int)($data['skipLines'] ?? 0),
			hasHeader: (bool)($data['hasHeader'] ?? true),
			dateFormat: (string)($data['dateFormat'] ?? 'd.m.Y'),
			decimalSeparator: (string)($data['decimalSeparator'] ?? ','),
			thousandsSeparator: (string)($data['thousandsSeparator'] ?? '.'),
			defaultCurrency: (string)($data['defaultCurrency'] ?? 'EUR'),
			includeStatuses: array_values(array_map('strval', (array)($data['includeStatuses'] ?? []))),
			excludeStatuses: array_values(array_map('strval', (array)($data['excludeStatuses'] ?? []))),
		);
	}

	/** @return array<string, mixed> */
	public function toArray(): array {
		return [
			'columns' => $this->columns,
			'delimiter' => $this->delimiter,
			'enclosure' => $this->enclosure,
			'encoding' => $this->encoding,
			'skipLines' => $this->skipLines,
			'hasHeader' => $this->hasHeader,
			'dateFormat' => $this->dateFormat,
			'decimalSeparator' => $this->decimalSeparator,
			'thousandsSeparator' => $this->thousandsSeparator,
			'defaultCurrency' => $this->defaultCurrency,
			'includeStatuses' => $this->includeStatuses,
			'excludeStatuses' => $this->excludeStatuses,
		];
	}

	public function withDateFormat(string $dateFormat): self {
		$data = $this->toArray();
		$data['dateFormat'] = $dateFormat;
		return self::fromArray($data);
	}
}
