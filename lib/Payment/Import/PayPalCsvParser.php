<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

/**
 * Import of the PayPal activity report ("Aktivitäten" > "Berichte" >
 * "Kontoauszüge/Aktivitäten herunterladen", format CSV, "Alle Transaktionen").
 *
 * PayPal names the columns in the account language; German and English
 * exports are recognised by their headers. Only completed transactions are
 * imported. The gross amount is the transaction amount (what the customer
 * paid, matched against the invoice); the PayPal fee is kept separately.
 *
 * Uncertainty: PayPal changes column sets without notice. Only the columns
 * below are required; unknown extra columns are ignored.
 */
final class PayPalCsvParser {
	/** @var array<string, array{columns: array<string, string|list<string>>, statuses: list<string>, decimal: string, thousands: string, date: list<string>}> */
	private const LAYOUTS = [
		'de' => [
			'columns' => [
				'bookingDate' => 'Datum',
				'counterpartyName' => 'Name',
				'status' => 'Status',
				'currency' => 'Währung',
				'amount' => 'Brutto',
				'fee' => 'Gebühr',
				'bankReference' => 'Transaktionscode',
				'remittance' => ['Rechnungsnummer', 'Betreff', 'Hinweis'],
			],
			'statuses' => ['Abgeschlossen'],
			'decimal' => ',',
			'thousands' => '.',
			'date' => ['d.m.Y'],
		],
		'en' => [
			'columns' => [
				'bookingDate' => 'Date',
				'counterpartyName' => 'Name',
				'status' => 'Status',
				'currency' => 'Currency',
				'amount' => 'Gross',
				'fee' => 'Fee',
				'bankReference' => 'Transaction ID',
				'remittance' => ['Invoice Number', 'Subject', 'Note'],
			],
			'statuses' => ['Completed'],
			'decimal' => '.',
			'thousands' => ',',
			// US exports use m/d/Y, other English locales d/m/Y; decided from the data.
			'date' => ['m/d/Y', 'd/m/Y'],
		],
	];

	public function __construct(
		private readonly CsvStatementParser $csv = new CsvStatementParser(),
	) {
	}

	public function parse(string $content): BankStatement {
		$delimiter = $this->detectDelimiter($content);
		[$rawHeader] = $this->csv->readRows($content, new CsvColumnMapping(['bookingDate' => 0, 'amount' => 0], $delimiter));
		$header = array_map('mb_strtolower', $rawHeader ?? []);
		$layout = null;
		foreach (self::LAYOUTS as $candidate) {
			$required = [];
			foreach ($candidate['columns'] as $field => $refs) {
				if ($field !== 'remittance') {
					$required[] = mb_strtolower((string)$refs);
				}
			}
			if (array_diff($required, $header) === []) {
				$layout = $candidate;
				break;
			}
		}
		if ($layout === null) {
			throw new ImportException('This does not look like a PayPal activity export (German or English).');
		}

		// Optional remittance columns may be missing in some exports.
		$layout['columns']['remittance'] = array_values(array_filter(
			(array)$layout['columns']['remittance'],
			static fn (string $c) => in_array(mb_strtolower($c), $header, true),
		));
		if ($layout['columns']['remittance'] === []) {
			unset($layout['columns']['remittance']);
		}

		$format = $this->detectDateFormat($content, $layout, $delimiter);
		$statement = $this->csv->parse($content, $this->mapping($layout, $delimiter, $format), 'paypal');
		if (count($layout['date']) > 1 && $format === $layout['date'][0]) {
			// Ambiguous: every day value was <= 12. Tell the user which format we assumed.
			$ambiguous = $this->allDatesAmbiguous($content, $layout, $delimiter);
			if ($ambiguous) {
				return new BankStatement(
					$statement->transactions,
					warnings: array_merge($statement->warnings, [new ImportMessage('Date format could not be determined from the data; assumed %1$s.', [$format])]),
				);
			}
		}
		return $statement;
	}

	/** @param array{columns: array<string, string|list<string>>, statuses: list<string>, decimal: string, thousands: string, date: list<string>} $layout */
	private function mapping(array $layout, string $delimiter, string $dateFormat): CsvColumnMapping {
		return new CsvColumnMapping(
			columns: $layout['columns'],
			delimiter: $delimiter,
			dateFormat: $dateFormat,
			decimalSeparator: $layout['decimal'],
			thousandsSeparator: $layout['thousands'],
			includeStatuses: $layout['statuses'],
		);
	}

	private function firstLine(string $content): string {
		$pos = strcspn($content, "\r\n");
		return substr($content, 0, $pos);
	}

	private function detectDelimiter(string $content): string {
		$line = $this->firstLine($content);
		$counts = ['","' => substr_count($line, '","'), ',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];
		if ($counts['","'] > 0) {
			return ',';
		}
		unset($counts['","']);
		arsort($counts);
		return (string)array_key_first($counts);
	}

	/** @param array{columns: array<string, string|list<string>>, statuses: list<string>, decimal: string, thousands: string, date: list<string>} $layout */
	private function detectDateFormat(string $content, array $layout, string $delimiter): string {
		if (count($layout['date']) === 1) {
			return $layout['date'][0];
		}
		foreach ($this->dateValues($content, $layout, $delimiter) as $value) {
			if (preg_match('#^(\d{1,2})/(\d{1,2})/\d{4}$#', $value, $m)) {
				if ((int)$m[1] > 12) {
					return 'd/m/Y';
				}
				if ((int)$m[2] > 12) {
					return 'm/d/Y';
				}
			}
		}
		return $layout['date'][0];
	}

	/** @param array{columns: array<string, string|list<string>>, statuses: list<string>, decimal: string, thousands: string, date: list<string>} $layout */
	private function allDatesAmbiguous(string $content, array $layout, string $delimiter): bool {
		foreach ($this->dateValues($content, $layout, $delimiter) as $value) {
			if (preg_match('#^(\d{1,2})/(\d{1,2})/#', $value, $m) && ((int)$m[1] > 12 || (int)$m[2] > 12)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array{columns: array<string, string|list<string>>, statuses: list<string>, decimal: string, thousands: string, date: list<string>} $layout
	 * @return list<string>
	 */
	private function dateValues(string $content, array $layout, string $delimiter): array {
		$mapping = new CsvColumnMapping(['bookingDate' => (string)$layout['columns']['bookingDate'], 'amount' => (string)$layout['columns']['amount']], $delimiter);
		[$header, $rows] = $this->csv->readRows($content, $mapping);
		$col = array_search(mb_strtolower((string)$layout['columns']['bookingDate']), array_map('mb_strtolower', $header ?? []), true);
		if ($col === false) {
			return [];
		}
		return array_values(array_map(static fn (array $r) => $r[$col] ?? '', $rows));
	}
}
