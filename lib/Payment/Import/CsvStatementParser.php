<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use InvalidArgumentException;
use OCA\Faktura\Money\Money;

/**
 * Generic bank statement import from CSV with a user defined column mapping.
 *
 * Rows that cannot be read are skipped with a warning naming the line, so
 * that one odd row (e.g. a summary line at the end) does not block the
 * import. If no row at all can be read, the import fails.
 */
final class CsvStatementParser {
	/** Limit to keep a wrong file (or a huge one) from exhausting memory. */
	public const MAX_ROWS = 50000;

	public function parse(string $content, CsvColumnMapping $mapping, string $source = 'csv'): BankStatement {
		$warnings = [];
		[$header, $rows] = $this->readRows($content, $mapping, $warnings);
		$index = $this->resolveColumns($mapping, $header);

		$transactions = [];
		foreach ($rows as $lineNo => $row) {
			try {
				$tx = $this->row($row, $index, $mapping, $source);
			} catch (InvalidArgumentException $e) {
				$warnings[] = new ImportMessage('Line %1$s skipped: %2$s', [$lineNo, InvalidValueException::messageOf($e)]);
				continue;
			}
			if ($tx !== null) {
				$transactions[] = $tx;
			}
		}
		if ($transactions === [] && $rows !== [] && count($warnings) >= count($rows)) {
			throw new ImportException('No row could be read. Please check the column mapping. First problem: %1$s', [$warnings[0] ?? '']);
		}
		return new BankStatement($transactions, warnings: $warnings);
	}

	/** Whether all columns of the mapping exist in the file's header row. */
	public function fits(string $content, CsvColumnMapping $mapping): bool {
		try {
			[$header] = $this->readRows($content, $mapping);
			$this->resolveColumns($mapping, $header);
			return true;
		} catch (ImportException) {
			return false;
		}
	}

	/**
	 * Decodes the file and splits it into rows.
	 *
	 * @param list<ImportMessage> $warnings
	 * @return array{0: ?list<string>, 1: array<int, list<string>>} header (if any) and rows keyed by line number
	 */
	public function readRows(string $content, CsvColumnMapping $mapping, array &$warnings = []): array {
		$content = $this->decode($content, $mapping->encoding, $warnings);

		$handle = fopen('php://temp', 'r+');
		if ($handle === false) {
			throw new ImportException('Cannot open temporary stream.');
		}
		fwrite($handle, $content);
		rewind($handle);

		$header = null;
		$rows = [];
		$lineNo = 0;
		try {
			while (($fields = fgetcsv($handle, null, $mapping->delimiter, $mapping->enclosure, '')) !== false) {
				$lineNo++;
				if ($lineNo <= $mapping->skipLines) {
					continue;
				}
				if ($fields === [null] || implode('', array_map('trim', array_map('strval', $fields))) === '') {
					continue;
				}
				$fields = array_map(static fn ($f) => trim((string)$f), $fields);
				if ($mapping->hasHeader && $header === null) {
					$header = $fields;
					continue;
				}
				if (count($rows) >= self::MAX_ROWS) {
					throw new ImportException('The file has more than %1$s rows.', [self::MAX_ROWS]);
				}
				$rows[$lineNo] = $fields;
			}
		} finally {
			fclose($handle);
		}
		if ($mapping->hasHeader && $header === null) {
			throw new ImportException('The file is empty.');
		}
		return [$header, $rows];
	}

	/** @param list<ImportMessage> $warnings */
	public function decode(string $content, string $encoding, array &$warnings = []): string {
		if (str_starts_with($content, "\xEF\xBB\xBF")) {
			$content = substr($content, 3);
		} elseif (str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
			// UTF-16 with byte order mark (e.g. George exports), whatever was configured.
			$converted = @mb_convert_encoding(substr($content, 2), 'UTF-8', $content[0] === "\xFF" ? 'UTF-16LE' : 'UTF-16BE');
			if (!is_string($converted)) {
				throw new ImportException('Unsupported encoding: %1$s', ['UTF-16']);
			}
			return $converted;
		}
		if (strtoupper($encoding) !== 'UTF-8') {
			$converted = @mb_convert_encoding($content, 'UTF-8', $encoding);
			if (!is_string($converted)) {
				throw new ImportException('Unsupported encoding: %1$s', [$encoding]);
			}
			return $converted;
		}
		if (!mb_check_encoding($content, 'UTF-8')) {
			// Many bank exports are still Windows-1252 although UTF-8 was configured.
			$warnings[] = new ImportMessage('The file is not valid UTF-8 and was read as Windows-1252.');
			return (string)mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
		}
		return $content;
	}

	/**
	 * @param ?list<string> $header
	 * @return array<string, list<int>> field => column indexes
	 */
	private function resolveColumns(CsvColumnMapping $mapping, ?array $header): array {
		$byName = [];
		foreach ($header ?? [] as $i => $name) {
			$byName[mb_strtolower($name)] ??= $i;
		}
		$index = [];
		foreach ($mapping->columns as $field => $refs) {
			foreach ((array)$refs as $ref) {
				if (is_int($ref)) {
					$index[$field][] = $ref;
					continue;
				}
				$key = mb_strtolower(trim($ref));
				if (!isset($byName[$key])) {
					throw new ImportException('Column "%1$s" (for %2$s) was not found in the header.', [(string)$ref, new ImportMessage(CsvColumnMapping::LABELS[$field] ?? $field)]);
				}
				$index[$field][] = $byName[$key];
			}
		}
		return $index;
	}

	/**
	 * @param list<string> $row
	 * @param array<string, list<int>> $index
	 */
	private function row(array $row, array $index, CsvColumnMapping $m, string $source): ?BankTransaction {
		$get = static function (string $field) use ($row, $index): ?string {
			if (!isset($index[$field])) {
				return null;
			}
			$parts = [];
			foreach ($index[$field] as $i) {
				if (isset($row[$i]) && $row[$i] !== '') {
					$parts[] = $row[$i];
				}
			}
			$value = trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '');
			return $value === '' ? null : $value;
		};

		if (isset($index['status'])) {
			$status = $get('status');
			if ($m->includeStatuses !== [] && !in_array($status, $m->includeStatuses, true)) {
				return null;
			}
			if (in_array($status, $m->excludeStatuses, true)) {
				return null;
			}
		}

		$currency = $get('currency') ?? $m->defaultCurrency;
		$amount = $this->amount($get, $currency, $m);
		if ($amount->isZero()) {
			// Information lines some banks put between the bookings (e.g. notices with amount 0).
			return null;
		}

		$bookingDate = $get('bookingDate') ?? throw new InvalidValueException('missing booking date');
		$valueDate = $get('valueDate');
		$fee = $get('fee');
		$iban = $get('counterpartyIban');

		return new BankTransaction(
			bookingDate: CsvValueParser::date($bookingDate, $m->dateFormat),
			amount: $amount,
			valueDate: $valueDate !== null ? CsvValueParser::date($valueDate, $m->dateFormat) : null,
			counterpartyName: $get('counterpartyName') ?? $get($amount->isNegative() ? 'creditorName' : 'debtorName'),
			counterpartyIban: $iban !== null ? strtoupper(str_replace(' ', '', $iban)) : null,
			counterpartyBic: $get('counterpartyBic'),
			remittanceInfo: $get('remittance') ?? '',
			creditorReference: $get('creditorReference'),
			endToEndId: $get('endToEndId'),
			bankReference: $get('bankReference'),
			fee: $fee !== null ? CsvValueParser::amount($fee, $currency, $m->decimalSeparator, $m->thousandsSeparator) : null,
			source: $source,
		);
	}

	/** @param callable(string): ?string $get */
	private function amount(callable $get, string $currency, CsvColumnMapping $m): Money {
		$parse = static fn (string $v): Money => CsvValueParser::amount($v, $currency, $m->decimalSeparator, $m->thousandsSeparator);
		$single = $get('amount');
		if ($single !== null) {
			return $parse($single);
		}
		$credit = $get('credit');
		$debit = $get('debit');
		$creditAmount = $credit !== null ? $parse($credit) : null;
		$debitAmount = $debit !== null ? $parse($debit) : null;
		if ($creditAmount !== null && !$creditAmount->isZero()) {
			if ($debitAmount !== null && !$debitAmount->isZero()) {
				throw new InvalidValueException('both credit and debit are filled');
			}
			return $creditAmount->isNegative() ? $creditAmount->negated() : $creditAmount;
		}
		if ($debitAmount !== null && !$debitAmount->isZero()) {
			return $debitAmount->isNegative() ? $debitAmount : $debitAmount->negated();
		}
		throw new InvalidValueException('missing amount');
	}
}
