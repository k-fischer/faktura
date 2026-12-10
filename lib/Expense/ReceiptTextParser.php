<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Expense;

/**
 * Guesses expense fields from the plain text of a receipt (text layer of a
 * PDF, or OCR output of a scan or photo).
 *
 * This is a heuristic for convenience only: it finds the gross total, the
 * VAT rate, the date, a receipt number and a VAT ID. The result has the same
 * shape as InboundInvoiceReader's, with format "text", one gross line and
 * the warning "guessed" so the editor asks the user to check everything.
 */
class ReceiptTextParser {
	private const TOTAL_WORDS = '(?:gesamtbetrag|rechnungsbetrag|endbetrag|bruttobetrag|zu\s+zahlen|zahlbetrag|summe|gesamt|total|betrag)';
	private const NUMBER_WORDS = '(?:rechnungs?\s*-?\s*(?:nr|nummer|no)|re\s*-?\s*nr|beleg\s*-?\s*(?:nr|nummer)|bon\s*-?\s*(?:nr|nummer)|invoice\s*(?:no|number|\#))';
	/** EU VAT ID prefixes (incl. XI for Northern Ireland, EL for Greece) */
	private const VAT_PREFIXES = 'AT|BE|BG|CY|CZ|DE|DK|EE|EL|ES|FI|FR|HR|HU|IE|IT|LT|LU|LV|MT|NL|PL|PT|RO|SE|SI|SK|XI';
	private const MAX_TEXT = 200000;

	/**
	 * @param list<string> $knownRates VAT rates that may occur, e.g. ['20', '13', '10'] or ['19', '7']
	 * @param ?string $ownVatId the company's VAT ID, never suggested as supplier's
	 * @return array<string, mixed>|null null when nothing useful was found
	 */
	public function parse(string $text, array $knownRates, ?string $ownVatId, string $format = 'text'): ?array {
		$text = mb_substr(str_replace("\r", '', $text), 0, self::MAX_TEXT);
		$lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn (string $l) => $l !== ''));
		if ($lines === []) {
			return null;
		}

		$total = $this->total($lines);
		$date = $this->date($text);
		$vatId = $this->vatId($text, $ownVatId);
		$number = $this->number($text);
		[$rate, $severalRates] = $this->rate($text, $knownRates);
		if ($total === null && $date === null && $vatId === null && $number === null) {
			return null;
		}

		$warnings = ['guessed'];
		if ($severalRates) {
			$warnings[] = 'several_rates';
		}
		if ($total === null) {
			$warnings[] = 'no_total';
		}
		return [
			'format' => $format,
			'invoiceNumber' => $number,
			'issueDate' => $date,
			'dueDate' => null,
			'supplierName' => $this->supplierName($lines),
			'supplierVatId' => $vatId,
			'supplierCountry' => $vatId !== null ? (substr($vatId, 0, 2) === 'EL' ? 'GR' : substr($vatId, 0, 2)) : null,
			'currency' => null,
			'creditNote' => false,
			'paymentMethod' => null,
			'total' => $total,
			'amountsAreGross' => true,
			'lines' => $total === null ? [] : [[
				'amount' => $total,
				'vatRate' => $rate ?? '0',
				'category' => 'other',
				'description' => '',
			]],
			'warnings' => $warnings,
		];
	}

	/**
	 * The largest amount on a line with a total keyword; amounts on such
	 * lines are usually the gross total (the net or VAT sums are smaller).
	 *
	 * @param list<string> $lines
	 */
	private function total(array $lines): ?string {
		$best = null;
		foreach ($lines as $i => $line) {
			if (preg_match('/\b' . self::TOTAL_WORDS . '\b/iu', $line) !== 1 || preg_match('/\b(?:netto|mwst|ust|vat|steuer)\b/iu', $line) === 1) {
				continue;
			}
			// The amount may be on the next line in column layouts
			$candidates = $this->amounts($line);
			if ($candidates === [] && isset($lines[$i + 1])) {
				$candidates = $this->amounts($lines[$i + 1]);
			}
			foreach ($candidates as $cents) {
				if ($best === null || $cents > $best) {
					$best = $cents;
				}
			}
		}
		return $best !== null && $best > 0 ? intdiv($best, 100) . '.' . str_pad((string)($best % 100), 2, '0', STR_PAD_LEFT) : null;
	}

	/** @return list<int> amounts in cents: 1.234,56 / 1 234,56 / 1234,56 / 1234.56 */
	private function amounts(string $line): array {
		preg_match_all('/(?<![\d.,])(\d{1,3}(?:[.\' ]\d{3})+|\d+)([.,])(\d{2})(?![\d%])/u', $line, $m, PREG_SET_ORDER);
		$out = [];
		foreach ($m as $match) {
			$int = preg_replace('/[.\' ]/', '', $match[1]);
			if ($int === null || strlen($int) > 9) {
				continue;
			}
			$out[] = (int)$int * 100 + (int)$match[3];
		}
		return $out;
	}

	private function date(string $text): ?string {
		if (preg_match_all('/(?<!\d)(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4}|\d{2})(?!\d)|(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)/', $text, $m, PREG_SET_ORDER) === false) {
			return null;
		}
		foreach ($m as $match) {
			if (($match[4] ?? '') !== '') {
				[$y, $mo, $d] = [(int)$match[4], (int)$match[5], (int)$match[6]];
			} else {
				[$d, $mo, $y] = [(int)$match[1], (int)$match[2], (int)$match[3]];
				if ($y < 100) {
					$y += 2000;
				}
			}
			if ($y >= 2000 && $y <= 2099 && checkdate($mo, $d, $y)) {
				return sprintf('%04d-%02d-%02d', $y, $mo, $d);
			}
		}
		return null;
	}

	private function vatId(string $text, ?string $own): ?string {
		$own = $own !== null ? strtoupper((string)preg_replace('/\s+/', '', $own)) : null;
		preg_match_all('/\b(' . self::VAT_PREFIXES . ')\s?((?:U\s?)?[0-9][0-9A-Z ]{6,13}[0-9A-Z])\b/', strtoupper($text), $m, PREG_SET_ORDER);
		foreach ($m as $match) {
			$id = $match[1] . preg_replace('/\s+/', '', $match[2]);
			if ($id === $own || !self::plausibleVatId($id)) {
				continue;
			}
			return $id;
		}
		return null;
	}

	private static function plausibleVatId(string $id): bool {
		return match (substr($id, 0, 2)) {
			'AT' => preg_match('/^ATU\d{8}$/', $id) === 1,
			'DE' => preg_match('/^DE\d{9}$/', $id) === 1,
			default => preg_match('/^[A-Z]{2}[0-9A-Z]{8,12}$/', $id) === 1,
		};
	}

	private function number(string $text): ?string {
		if (preg_match('/' . self::NUMBER_WORDS . '\.?\s*[:#]?\s*([A-Z0-9][A-Z0-9\-\/.]{0,30}[A-Z0-9])/iu', $text, $m) === 1 && preg_match('/\d/', $m[1]) === 1) {
			return mb_substr($m[1], 0, 64);
		}
		return null;
	}

	/**
	 * @param list<string> $known
	 * @return array{0: ?string, 1: bool} the rate seen most often, and whether several known rates occur
	 */
	private function rate(string $text, array $known): array {
		preg_match_all('/(?<![\d,.])(\d{1,2})(?:[.,](\d{1,2}))?\s?%/', $text, $m, PREG_SET_ORDER);
		$seen = [];
		foreach ($m as $match) {
			$rate = $match[1] . (isset($match[2]) && trim($match[2], '0') !== '' ? '.' . rtrim($match[2], '0') : '');
			if (in_array($rate, $known, true)) {
				$seen[$rate] = ($seen[$rate] ?? 0) + 1;
			}
		}
		if ($seen === []) {
			return [null, false];
		}
		arsort($seen);
		return [(string)array_key_first($seen), count($seen) > 1];
	}

	/** @param list<string> $lines */
	private function supplierName(array $lines): ?string {
		foreach (array_slice($lines, 0, 5) as $line) {
			if (preg_match('/\p{L}{3}/u', $line) === 1 && preg_match('/\d{2}[.\/-]\d{2}|rechnung|invoice|beleg|quittung|kassenbon/iu', $line) !== 1) {
				return mb_substr($line, 0, 255);
			}
		}
		return null;
	}
}
