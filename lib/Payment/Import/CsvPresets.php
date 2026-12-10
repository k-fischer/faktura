<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

/**
 * Column mappings for the CSV exports of common Austrian and German banks,
 * and detection of the bank from the file, so that such a file imports
 * without asking the user for the columns.
 *
 * Detection: a preset with a header row matches when one of the first
 * lines contains all column names it maps (case insensitive); the lines
 * above it become skipLines, since several banks put a variable number of
 * account and balance lines on top. A preset without header row (ELBA,
 * BAWAG) matches by the shape of the first line (column count and a pattern
 * per column). If several presets match, the one naming more columns wins.
 *
 * Encoding is detected as well: a file that is valid UTF-8 is read as such,
 * otherwise with the preset's encoding.
 *
 * Every preset names its source and how sure we are about the layout; bank
 * exports change without notice, so a preset only fills in a mapping the
 * user can still adjust in the mapping dialog.
 */
final class CsvPresets {
	/** Lines searched for the header row. */
	private const MAX_PREAMBLE = 30;

	/**
	 * Preset keys:
	 * - name: shown in the mapping dialog and after the import
	 * - mapping: CsvColumnMapping::fromArray() data (skipLines is detected)
	 * - optional: fields that are dropped when their column is missing (configurable exports, layout variants)
	 * - require: further column titles that must be present, to tell similar layouts apart
	 * - delimiters: other delimiters to try besides mapping.delimiter
	 * - rowPattern: for exports without header row, one regex per column of a data row
	 *
	 * Sources were checked in December 2026. "RechnungsFee samples" are the anonymised real
	 * exports at https://github.com/nicolettas-muggelbude/RechnungsFee/tree/main/vorlagen/bank-csv
	 * (2025-12).
	 *
	 * @return array<string, array{name: string, mapping: array<string, mixed>, optional?: list<string>, require?: list<string>, delimiters?: list<string>, rowPattern?: list<string>}>
	 */
	private static function definitions(): array {
		$date = '/^\d{2}\.\d{2}\.\d{4}$/';
		$amount = '/^[+-]?\d{1,3}(\.?\d{3})*(,\d+)?$/';
		return [
			// Confidence: medium. George lets the user choose the fields, their order, the delimiter
			// and the quoting; the file is UTF-16LE. Labels from
			// https://github.com/salzrat/george-and-revolut-to-qif (examples/data/george.csv, 2026) and
			// https://github.com/firefly-iii/import-configurations/tree/main/at/erstebank (2022).
			// Only booking date, partner name and amount are required.
			'george' => [
				'name' => 'George (Erste Bank, Sparkassen AT)',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungsdatum', 'valueDate' => 'Valutadatum', 'amount' => 'Betrag',
						'currency' => 'Währung', 'counterpartyName' => 'Partnername', 'counterpartyIban' => 'Partner IBAN',
						'counterpartyBic' => 'BIC/SWIFT', 'remittance' => ['Zahlungsreferenz', 'Buchungs-Details'],
						'bankReference' => 'Buchungsreferenz',
					],
					'delimiter' => ';', 'encoding' => 'UTF-16LE', 'dateFormat' => 'd.m.Y',
				],
				'optional' => ['valueDate', 'currency', 'counterpartyIban', 'counterpartyBic', 'remittance', 'bankReference'],
				'delimiters' => [','],
			],
			// Confidence: high for the column layout (no header row), medium for the encoding.
			// Buchungsdatum;Text (payer, IBAN and reference embedded);Valutadatum;Betrag;Währung;Zeitstempel.
			// https://github.com/BananaAccounting/Austria/tree/main/ImportApps/rbm_import_bank_statement_csv (2023-06),
			// bank2ynab.conf "AT Raiffeisen Bank 2021 checking", firefly-iii import-configurations at/raiffeisenbank.
			// Not confirmed for Volksbank AT, which is therefore not covered.
			'elba' => [
				'name' => 'Raiffeisen ELBA (AT)',
				'mapping' => [
					'columns' => ['bookingDate' => 0, 'remittance' => 1, 'valueDate' => 2, 'amount' => 3, 'currency' => 4],
					'delimiter' => ';', 'hasHeader' => false, 'encoding' => 'Windows-1252', 'dateFormat' => 'd.m.Y',
				],
				'rowPattern' => [$date, '/./', $date, $amount, '/^[A-Z]{3}$/', '/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}(:\d{2})?(:\d+)?$/'],
			],
			// Confidence: high. No header row: Eigene IBAN;Text;Buchungsdatum;Valutadatum;Betrag (+/-);Währung,
			// ISO-8859-1, sometimes with a UTF-8 byte order mark. easybank uses the same platform.
			// https://github.com/kelvan/money_parser_rs (src/reader/easybank.rs),
			// https://github.com/matthaeusragg/monoso (__tests__/test-parse-csv.test.ts, 2025-11),
			// firefly-iii import-configurations at/easybank.
			'bawag' => [
				'name' => 'BAWAG / easybank (AT)',
				'mapping' => [
					'columns' => ['remittance' => 1, 'bookingDate' => 2, 'valueDate' => 3, 'amount' => 4, 'currency' => 5],
					'delimiter' => ';', 'hasHeader' => false, 'encoding' => 'Windows-1252', 'dateFormat' => 'd.m.Y',
				],
				'rowPattern' => ['/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', '/./', $date, $date, $amount, '/^[A-Z]{3}$/'],
			],
			// Confidence: high. "CSV-CAMT V2" and "CSV-CAMT V8" have the same columns; dates with
			// two-digit year; pending bookings are marked in "Info".
			// RechnungsFee samples sparkasse-lzo-camt-v2.csv / -v8.csv, firefly-iii de/sparkasse/csv-camt52v8.json.
			'sparkasse-camt' => [
				'name' => 'Sparkasse DE (CSV-CAMT)',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungstag', 'valueDate' => 'Valutadatum', 'amount' => 'Betrag', 'currency' => 'Waehrung',
						'counterpartyName' => 'Beguenstigter/Zahlungspflichtiger', 'counterpartyIban' => 'Kontonummer/IBAN',
						'counterpartyBic' => 'BIC (SWIFT-Code)', 'remittance' => 'Verwendungszweck',
						'endToEndId' => 'Kundenreferenz (End-to-End)', 'status' => 'Info',
					],
					'delimiter' => ';', 'encoding' => 'Windows-1252', 'dateFormat' => 'd.m.y',
					'excludeStatuses' => ['Umsatz vorgemerkt'],
				],
			],
			// Confidence: high. "CSV-MT940": "Kontonummer" holds the IBAN, "BLZ" the BIC, the reference
			// has the SEPA tags (EREF+, SVWZ+) inline. RechnungsFee sample sparkasse-lzo-mt940.csv.
			'sparkasse-mt940' => [
				'name' => 'Sparkasse DE (CSV-MT940)',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungstag', 'valueDate' => 'Valutadatum', 'amount' => 'Betrag', 'currency' => 'Waehrung',
						'counterpartyName' => 'Beguenstigter/Zahlungspflichtiger', 'counterpartyIban' => 'Kontonummer',
						'counterpartyBic' => 'BLZ', 'remittance' => 'Verwendungszweck', 'status' => 'Info',
					],
					'delimiter' => ';', 'encoding' => 'Windows-1252', 'dateFormat' => 'd.m.y',
					'excludeStatuses' => ['Umsatz vorgemerkt'],
				],
			],
			// Confidence: high. Current Atruvia layout (Volksbanken, Raiffeisenbanken, Sparda, GLS), UTF-8 with BOM.
			// RechnungsFee samples vr-teilhaberbank.csv, gls-bank.csv, sparda-bank-west.csv;
			// https://github.com/sercxanto/go-homebank-csv (pkg/parser/testfiles/volksbank, 2023-10).
			'vr' => [
				'name' => 'Volksbank / Raiffeisenbank DE (VR Banking)',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungstag', 'valueDate' => 'Valutadatum', 'amount' => 'Betrag', 'currency' => 'Waehrung',
						'counterpartyName' => 'Name Zahlungsbeteiligter', 'counterpartyIban' => 'IBAN Zahlungsbeteiligter',
						'counterpartyBic' => 'BIC (SWIFT-Code) Zahlungsbeteiligter', 'remittance' => 'Verwendungszweck',
					],
					'delimiter' => ';', 'encoding' => 'UTF-8', 'dateFormat' => 'd.m.Y',
				],
			],
			// Confidence: high. Classic Deutsche Bank export: 4 lines on top, "Betrag" often empty,
			// debits negative in "Soll", credits in "Haben", balance line "Kontostand;..." at the end.
			// https://github.com/BananaAccounting/Germany/tree/main/importApps/deutschebank_import_bank_statement_csv
			// (test cases up to 2024-01), bank2ynab.conf "DE Deutsche Bank". The English UI exports
			// English headers and m/d/Y dates, which this preset does not cover.
			'deutsche-bank' => [
				'name' => 'Deutsche Bank',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungstag', 'valueDate' => 'Wert', 'credit' => 'Haben', 'debit' => 'Soll',
						'currency' => 'Währung', 'counterpartyName' => 'Begünstigter / Auftraggeber', 'counterpartyIban' => 'IBAN',
						'counterpartyBic' => 'BIC', 'remittance' => 'Verwendungszweck', 'endToEndId' => 'Kundenreferenz',
						'status' => 'Buchungstag',
					],
					'delimiter' => ';', 'encoding' => 'Windows-1252', 'dateFormat' => 'd.m.Y',
					'excludeStatuses' => ['Kontostand'],
				],
			],
			// Confidence: high. Postbank since the move to the Deutsche Bank platform (2023), also newer
			// Deutsche Bank exports: "IBAN / Kontonummer", 7 lines on top, UTF-8 with BOM, days and months
			// without leading zero. RechnungsFee sample postbank.csv; firefly-iii de/deutschebank (2025-11).
			'postbank' => [
				'name' => 'Postbank / Deutsche Bank (since 2023)',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungstag', 'valueDate' => 'Wert', 'credit' => 'Haben', 'debit' => 'Soll',
						'currency' => 'Währung', 'counterpartyName' => 'Begünstigter / Auftraggeber',
						'counterpartyIban' => 'IBAN / Kontonummer', 'counterpartyBic' => 'BIC', 'remittance' => 'Verwendungszweck',
						'endToEndId' => 'Kundenreferenz', 'status' => 'Buchungstag',
					],
					'delimiter' => ';', 'encoding' => 'UTF-8', 'dateFormat' => 'd.m.Y',
					'excludeStatuses' => ['Kontostand'],
				],
			],
			// Confidence: high. Payer and payee name are in the booking text (no separate columns).
			// RechnungsFee sample commerzbank.csv (2025).
			'commerzbank' => [
				'name' => 'Commerzbank',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungstag', 'valueDate' => 'Wertstellung', 'amount' => 'Betrag',
						'currency' => 'Währung', 'remittance' => 'Buchungstext',
					],
					'delimiter' => ';', 'encoding' => 'UTF-8', 'dateFormat' => 'd.m.Y',
				],
				'require' => ['Umsatzart', 'IBAN Kontoinhaber'],
			],
			// Confidence: high. Layout since the 2023 platform change: 4 lines on top, dates with two-digit
			// year, payer and payee in separate columns, delimiter ";" (some 2024 exports use ",").
			// RechnungsFee sample dkb.csv, https://github.com/siddhantgoel/beancount-dkb (tests),
			// https://github.com/sercxanto/go-homebank-csv (testfiles/dkb, 2024-12).
			'dkb' => [
				'name' => 'DKB',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungsdatum', 'valueDate' => 'Wertstellung', 'amount' => 'Betrag (€)',
						'debtorName' => 'Zahlungspflichtige*r', 'creditorName' => 'Zahlungsempfänger*in',
						'counterpartyIban' => 'IBAN', 'remittance' => 'Verwendungszweck', 'endToEndId' => 'Kundenreferenz',
						'status' => 'Status',
					],
					'delimiter' => ';', 'encoding' => 'UTF-8', 'dateFormat' => 'd.m.y',
					'excludeStatuses' => ['Vorgemerkt'],
				],
				'delimiters' => [','],
			],
			// Confidence: medium-high. DKB before 2023, ISO-8859-1. https://github.com/siddhantgoel/beancount-dkb
			// (tests of the legacy importer), firefly-iii de/dkb/csv-giro-legacy.json.
			'dkb-legacy' => [
				'name' => 'DKB (before 2023)',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungstag', 'valueDate' => 'Wertstellung', 'amount' => 'Betrag (EUR)',
						'counterpartyName' => 'Auftraggeber / Begünstigter', 'counterpartyIban' => 'Kontonummer',
						'counterpartyBic' => 'BLZ', 'remittance' => 'Verwendungszweck', 'endToEndId' => 'Kundenreferenz',
					],
					'delimiter' => ';', 'encoding' => 'Windows-1252', 'dateFormat' => 'd.m.Y',
				],
			],
			// Confidence: high. About 13 lines on top (account, period, optional balance and sorting),
			// ISO-8859-1. Current header "Buchung;Wertstellungsdatum;...;Betrag;Währung", older exports
			// have "Valuta" and a balance column. RechnungsFee samples ing.csv / ing-mit-saldo.csv,
			// https://github.com/siddhantgoel/beancount-ing.
			'ing' => [
				'name' => 'ING Deutschland',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchung', 'valueDate' => 'Wertstellungsdatum', 'amount' => 'Betrag',
						'counterpartyName' => 'Auftraggeber/Empfänger', 'remittance' => 'Verwendungszweck',
					],
					'delimiter' => ';', 'encoding' => 'Windows-1252', 'dateFormat' => 'd.m.Y',
				],
				'optional' => ['valueDate'],
			],
			// Confidence: high. Format since 2023, English headers whatever the app language.
			// https://github.com/siddhantgoel/beancount-n26 (v1.2.0 tests).
			'n26' => [
				'name' => 'N26',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Booking Date', 'valueDate' => 'Value Date', 'amount' => 'Amount (EUR)',
						'counterpartyName' => 'Partner Name', 'counterpartyIban' => 'Partner Iban', 'remittance' => 'Payment Reference',
					],
					'delimiter' => ',', 'encoding' => 'UTF-8', 'dateFormat' => 'Y-m-d',
					'decimalSeparator' => '.', 'thousandsSeparator' => ',',
				],
			],
			// Confidence: medium. N26 before 2023 (German app language). beancount-n26 (older tests).
			'n26-legacy' => [
				'name' => 'N26 (before 2023)',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Datum', 'amount' => 'Betrag (EUR)', 'counterpartyName' => 'Empfänger',
						'counterpartyIban' => 'Kontonummer', 'remittance' => 'Verwendungszweck',
					],
					'delimiter' => ',', 'encoding' => 'UTF-8', 'dateFormat' => 'Y-m-d',
					'decimalSeparator' => '.', 'thousandsSeparator' => ',',
				],
				'require' => ['Transaktionstyp'],
			],
			// Confidence: high. Lines on top and a balance line at the end, pending bookings with
			// "offen" as booking date, every line ends with ";". Payer / payee are inside "Buchungstext".
			// https://github.com/sercxanto/go-homebank-csv (testfiles/comdirect, 2023-10).
			'comdirect' => [
				'name' => 'comdirect',
				'mapping' => [
					'columns' => [
						'bookingDate' => 'Buchungstag', 'valueDate' => 'Wertstellung (Valuta)', 'amount' => 'Umsatz in EUR',
						'remittance' => 'Buchungstext', 'status' => 'Buchungstag',
					],
					'delimiter' => ';', 'encoding' => 'Windows-1252', 'dateFormat' => 'd.m.Y',
					'excludeStatuses' => ['offen', 'Alter Kontostand', 'Neuer Kontostand', 'Buchungstag'],
				],
			],
		];
	}

	/**
	 * For the mapping dialog.
	 *
	 * @return list<array{id: string, name: string, mapping: array<string, mixed>}>
	 */
	public static function list(): array {
		$result = [];
		foreach (self::definitions() as $id => $preset) {
			$result[] = ['id' => $id, 'name' => $preset['name'], 'mapping' => self::mapping($id)?->toArray() ?? []];
		}
		usort($result, static fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));
		return $result;
	}

	public static function name(string $id): ?string {
		return self::definitions()[$id]['name'] ?? null;
	}

	public static function mapping(string $id): ?CsvColumnMapping {
		$preset = self::definitions()[$id] ?? null;
		return $preset === null ? null : CsvColumnMapping::fromArray($preset['mapping']);
	}

	/**
	 * @return ?array{id: string, mapping: CsvColumnMapping} the matching preset, with skipLines and encoding set for this file
	 */
	public static function detect(string $content): ?array {
		$isUtf8 = self::isUtf8($content);
		$lines = self::lines((new CsvStatementParser())->decode($content, 'UTF-8'));
		$best = null;
		foreach (self::definitions() as $id => $preset) {
			$data = $preset['mapping'];
			$optional = $preset['optional'] ?? [];
			$required = array_merge(
				self::columnNames(array_diff_key((array)$data['columns'], array_flip($optional))),
				array_map(static fn (string $n) => mb_strtolower($n), $preset['require'] ?? []),
			);
			foreach (array_merge([(string)($data['delimiter'] ?? ';')], $preset['delimiters'] ?? []) as $delimiter) {
				if (isset($preset['rowPattern'])) {
					$match = self::matchRow($lines, $delimiter, $preset['rowPattern']);
					$score = count($preset['rowPattern']);
				} else {
					$match = self::findHeader($lines, $delimiter, $required);
					$score = count($required);
				}
				if ($match === null) {
					continue;
				}
				if ($best === null || $score > $best['score']) {
					$data['delimiter'] = $delimiter;
					$data['skipLines'] = $match['line'];
					if ($match['header'] !== null) {
						$data['columns'] = self::presentColumns((array)$data['columns'], $optional, $match['header']);
					}
					if ($isUtf8) {
						$data['encoding'] = 'UTF-8';
					}
					$best = ['id' => $id, 'mapping' => CsvColumnMapping::fromArray($data), 'score' => $score];
				}
				break;
			}
		}
		return $best === null ? null : ['id' => $best['id'], 'mapping' => $best['mapping']];
	}

	/**
	 * Drops optional columns the file does not have.
	 *
	 * @param array<string, string|int|list<string|int>> $columns
	 * @param list<string> $optional
	 * @param list<string> $header lower case column titles
	 * @return array<string, string|int|list<string|int>>
	 */
	private static function presentColumns(array $columns, array $optional, array $header): array {
		foreach ($optional as $field) {
			if (!isset($columns[$field])) {
				continue;
			}
			$refs = array_values(array_filter((array)$columns[$field],
				static fn ($ref) => is_int($ref) || in_array(mb_strtolower(trim($ref)), $header, true)));
			if ($refs === []) {
				unset($columns[$field]);
			} else {
				$columns[$field] = is_array($columns[$field]) ? $refs : $refs[0];
			}
		}
		return $columns;
	}

	/** Whether the file is UTF-8 (or UTF-16 with byte order mark, which the parser converts). */
	private static function isUtf8(string $content): bool {
		return str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF") || mb_check_encoding($content, 'UTF-8');
	}

	/** @return list<string> the first lines of the file */
	private static function lines(string $content): array {
		$lines = preg_split('/\r\n|\r|\n/', substr($content, 0, 64 * 1024)) ?: [];
		return array_slice($lines, 0, self::MAX_PREAMBLE);
	}

	/**
	 * @param array<string, string|int|list<string|int>> $columns
	 * @return list<string> lower case column names the columns refer to
	 */
	private static function columnNames(array $columns): array {
		$names = [];
		foreach ($columns as $refs) {
			foreach ((array)$refs as $ref) {
				if (is_string($ref)) {
					$names[] = mb_strtolower(trim($ref));
				}
			}
		}
		return array_values(array_unique($names));
	}

	/**
	 * @param list<string> $lines
	 * @param list<string> $names
	 * @return ?array{line: int, header: list<string>} index and lower case cells of the header line
	 */
	private static function findHeader(array $lines, string $delimiter, array $names): ?array {
		foreach ($lines as $i => $line) {
			if (!str_contains($line, $delimiter)) {
				continue;
			}
			$cells = array_map(static fn ($c) => mb_strtolower(trim((string)$c)), str_getcsv($line, $delimiter, '"', ''));
			if (array_diff($names, $cells) === []) {
				return ['line' => $i, 'header' => $cells];
			}
		}
		return null;
	}

	/**
	 * Headerless presets: the first non-empty line must have exactly one
	 * cell per pattern, each matching.
	 *
	 * @param list<string> $lines
	 * @param list<string> $patterns
	 * @return ?array{line: int, header: null}
	 */
	private static function matchRow(array $lines, string $delimiter, array $patterns): ?array {
		foreach ($lines as $line) {
			if (trim($line) === '') {
				continue;
			}
			$cells = str_getcsv($line, $delimiter, '"', '');
			if (count($cells) !== count($patterns)) {
				return null;
			}
			foreach ($patterns as $i => $pattern) {
				if (!preg_match($pattern, trim((string)$cells[$i]))) {
					return null;
				}
			}
			return ['line' => 0, 'header' => null];
		}
		return null;
	}
}
