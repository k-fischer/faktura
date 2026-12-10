<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Import;

use OCA\Faktura\Payment\Import\CsvColumnMapping;
use OCA\Faktura\Payment\Import\CsvPresets;
use OCA\Faktura\Payment\Import\CsvStatementParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The fixtures in tests/Fixtures/payments/presets are synthetic files in the
 * layout (lines on top, encoding, quoting, footer) of each bank's export.
 */
final class CsvPresetsTest extends TestCase {
	/**
	 * file => [preset, number of transactions, first transaction: date, amount in cents, name, IBAN, part of the reference]
	 */
	public static function fileProvider(): array {
		return [
			'George (UTF-16)' => ['george.csv', 'george', 2, '2026-12-08', 120000, 'Beispiel GmbH', 'AT022050302101023600', 'RE-2026-0012 Überweisung'],
			'George, fewer fields, comma' => ['george_comma.csv', 'george', 2, '2026-12-08', 120000, 'Beispiel GmbH', null, 'RE-2026-0012'],
			'ELBA' => ['elba.csv', 'elba', 2, '2026-12-08', 120000, null, null, 'Auftraggeber: Beispiel GmbH'],
			'BAWAG' => ['bawag.csv', 'bawag', 2, '2026-12-08', 120000, null, null, 'Beispiel GmbH|RE-2026-0012'],
			'Sparkasse CSV-CAMT' => ['sparkasse_camt.csv', 'sparkasse-camt', 2, '2026-12-08', 120000, 'Müller GmbH', 'DE02100100100006820101', 'RE-2026-0012'],
			'Sparkasse CSV-MT940' => ['sparkasse_mt940.csv', 'sparkasse-mt940', 2, '2026-12-08', 120000, 'Müller GmbH', 'DE02100100100006820101', 'SVWZ+RE-2026-0012'],
			'Volksbank' => ['vr.csv', 'vr', 2, '2026-12-08', 120000, 'Müller GmbH', 'DE02100100100006820101', 'RE-2026-0012'],
			'Deutsche Bank' => ['deutsche_bank.csv', 'deutsche-bank', 2, '2026-12-08', 120000, 'Müller GmbH', 'DE02100100100006820101', 'RE-2026-0012'],
			'Postbank' => ['postbank.csv', 'postbank', 2, '2026-12-08', 120000, 'Müller GmbH', 'DE02100100100006820101', 'RE-2026-0012'],
			'Commerzbank' => ['commerzbank.csv', 'commerzbank', 2, '2026-12-08', 120000, null, null, 'Müller GmbH RE-2026-0012'],
			'DKB' => ['dkb.csv', 'dkb', 2, '2026-12-08', 120000, 'Müller GmbH', 'DE02100100100006820101', 'RE-2026-0012'],
			'DKB before 2023' => ['dkb_legacy.csv', 'dkb-legacy', 2, '2022-12-08', 120000, 'Müller GmbH', 'DE02100100100006820101', 'RE-2022-0012'],
			'ING' => ['ing.csv', 'ing', 2, '2026-12-08', 120000, 'Müller GmbH', null, 'RE-2026-0012'],
			'ING with Valuta and balance' => ['ing_valuta.csv', 'ing', 1, '2022-12-08', 120000, 'Müller GmbH', null, 'RE-2022-0012'],
			'N26' => ['n26.csv', 'n26', 2, '2026-12-08', 120000, 'Müller GmbH', 'DE02100100100006820101', 'RE-2026-0012'],
			'N26 before 2023' => ['n26_legacy.csv', 'n26-legacy', 1, '2022-12-08', 120000, 'Müller GmbH', 'DE02100100100006820101', 'RE-2022-0012'],
			'comdirect' => ['comdirect.csv', 'comdirect', 2, '2026-12-08', 120000, null, null, 'Auftraggeber: Müller GmbH'],
		];
	}

	#[DataProvider('fileProvider')]
	public function testDetectsAndParsesBankExport(string $file, string $preset, int $count, string $date, int $amount, ?string $name, ?string $iban, string $reference): void {
		$content = (string)file_get_contents(__DIR__ . '/../../../Fixtures/payments/presets/' . $file);
		$detected = CsvPresets::detect($content);
		self::assertNotNull($detected);
		self::assertSame($preset, $detected['id']);

		$statement = (new CsvStatementParser())->parse($content, $detected['mapping']);
		self::assertSame([], array_map('strval', $statement->warnings));
		self::assertCount($count, $statement->transactions);
		$tx = $statement->transactions[0];
		self::assertSame($date, $tx->bookingDate);
		self::assertSame($amount, $tx->amount->getMinor());
		self::assertSame($name, $tx->counterpartyName);
		self::assertSame($iban, $tx->counterpartyIban);
		self::assertStringContainsString($reference, $tx->remittanceInfo);
		foreach (array_slice($statement->transactions, 1) as $other) {
			self::assertTrue($other->amount->isNegative(), 'the second booking of each fixture is outgoing');
		}
	}

	public function testDkbTakesPayeeForOutgoingMoney(): void {
		$content = (string)file_get_contents(__DIR__ . '/../../../Fixtures/payments/presets/dkb.csv');
		$detected = CsvPresets::detect($content);
		self::assertNotNull($detected);
		$statement = (new CsvStatementParser())->parse($content, $detected['mapping']);
		self::assertSame('Telekom Deutschland GmbH', $statement->transactions[1]->counterpartyName);
	}

	public function testDeutscheBankDebitIsNegative(): void {
		$content = (string)file_get_contents(__DIR__ . '/../../../Fixtures/payments/presets/deutsche_bank.csv');
		$detected = CsvPresets::detect($content);
		self::assertNotNull($detected);
		self::assertSame(4, $detected['mapping']->skipLines);
		$statement = (new CsvStatementParser())->parse($content, $detected['mapping']);
		self::assertSame(-5400, $statement->transactions[1]->amount->getMinor());
	}

	public function testOptionalColumnsAreDroppedWhenMissing(): void {
		$content = (string)file_get_contents(__DIR__ . '/../../../Fixtures/payments/presets/george_comma.csv');
		$detected = CsvPresets::detect($content);
		self::assertNotNull($detected);
		self::assertSame(',', $detected['mapping']->delimiter);
		self::assertSame(['bookingDate', 'amount', 'counterpartyName', 'remittance'], array_keys($detected['mapping']->columns));
		self::assertSame(['Zahlungsreferenz'], $detected['mapping']->columns['remittance']);
	}

	public function testUnknownLayoutIsNotDetected(): void {
		self::assertNull(CsvPresets::detect("Buchungsdatum;Betrag;Auftraggeber;Verwendungszweck\n08.12.2026;120,00;Beispiel GmbH;RE-1\n"));
		self::assertNull(CsvPresets::detect(''));
	}

	public function testListHasValidMappings(): void {
		$list = CsvPresets::list();
		self::assertGreaterThanOrEqual(15, count($list));
		foreach ($list as $preset) {
			self::assertNotSame('', $preset['name']);
			self::assertInstanceOf(CsvColumnMapping::class, CsvColumnMapping::fromArray($preset['mapping']));
		}
		self::assertSame('DKB', CsvPresets::name('dkb'));
		self::assertNull(CsvPresets::mapping('unknown'));
	}

	public function testExcludedStatusesAreSkippedSilently(): void {
		$mapping = new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag', 'status' => 'Datum'], excludeStatuses: ['Summe']);
		$statement = (new CsvStatementParser())->parse("Datum;Betrag\n01.12.2026;5,00\nSumme;5,00\n", $mapping);
		self::assertCount(1, $statement->transactions);
		self::assertSame([], $statement->warnings);
	}

	public function testDebtorAndCreditorNameDependOnDirection(): void {
		$mapping = new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag', 'debtorName' => 'Von', 'creditorName' => 'An']);
		$statement = (new CsvStatementParser())->parse("Datum;Betrag;Von;An\n01.12.2026;5,00;Kunde;Ich\n02.12.2026;-3,00;Ich;Lieferant\n", $mapping);
		self::assertSame('Kunde', $statement->transactions[0]->counterpartyName);
		self::assertSame('Lieferant', $statement->transactions[1]->counterpartyName);
	}

	public function testZeroAmountRowsAreSkipped(): void {
		$mapping = new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag']);
		$statement = (new CsvStatementParser())->parse("Datum;Betrag\n01.12.2026;0\n02.12.2026;1,00\n", $mapping);
		self::assertCount(1, $statement->transactions);
	}
}
