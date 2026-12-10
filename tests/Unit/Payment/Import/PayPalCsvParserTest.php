<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Import;

use OCA\Faktura\Payment\Import\ImportException;
use OCA\Faktura\Payment\Import\PayPalCsvParser;
use PHPUnit\Framework\TestCase;

final class PayPalCsvParserTest extends TestCase {
	public function testParsesGermanExport(): void {
		$csv = (string)file_get_contents(__DIR__ . '/../../../Fixtures/payments/paypal_de.csv');
		$statement = (new PayPalCsvParser())->parse("\xEF\xBB\xBF" . $csv);

		self::assertCount(2, $statement->transactions, 'pending row is skipped');
		$in = $statement->transactions[0];
		self::assertSame('2026-12-01', $in->bookingDate);
		self::assertSame(119000, $in->amount->getMinor());
		self::assertSame(-4190, $in->fee?->getMinor());
		self::assertSame('Anna Beispiel', $in->counterpartyName);
		self::assertSame('1AB23456CD789012E', $in->bankReference);
		self::assertSame('RE-2026-0007 Danke!', $in->remittanceInfo);
		self::assertSame('paypal', $in->source);
		self::assertSame(-1999, $statement->transactions[1]->amount->getMinor());
	}

	public function testParsesEnglishExportAndDetectsDayFirstDates(): void {
		$csv = "\"Date\",\"Time\",\"TimeZone\",\"Name\",\"Type\",\"Status\",\"Currency\",\"Gross\",\"Fee\",\"Net\",\"Transaction ID\",\"Subject\"\n"
			. "\"03/12/2026\",\"10:00:00\",\"GMT\",\"Jane Doe\",\"Payment Received\",\"Completed\",\"GBP\",\"1,000.00\",\"-35.20\",\"964.80\",\"9XY\",\"Invoice RE-2026-0009\"\n"
			. "\"25/12/2026\",\"10:00:00\",\"GMT\",\"John Doe\",\"Payment Received\",\"Completed\",\"EUR\",\"10.00\",\"-0.69\",\"9.31\",\"8XY\",\"\"\n";
		$statement = (new PayPalCsvParser())->parse($csv);
		self::assertSame([], $statement->warnings);
		self::assertSame('2026-12-03', $statement->transactions[0]->bookingDate);
		self::assertSame('GBP', $statement->transactions[0]->amount->getCurrency());
		self::assertSame(100000, $statement->transactions[0]->amount->getMinor());
		self::assertSame('Invoice RE-2026-0009', $statement->transactions[0]->remittanceInfo);
	}

	public function testWarnsWhenDateFormatIsAmbiguous(): void {
		$csv = "\"Date\",\"Name\",\"Status\",\"Currency\",\"Gross\",\"Fee\",\"Transaction ID\"\n"
			. "\"03/12/2026\",\"Jane\",\"Completed\",\"USD\",\"5.00\",\"0.00\",\"1\"\n";
		$statement = (new PayPalCsvParser())->parse($csv);
		self::assertSame('2026-03-12', $statement->transactions[0]->bookingDate);
		self::assertCount(1, $statement->warnings);
	}

	public function testRejectsOtherCsv(): void {
		$this->expectException(ImportException::class);
		(new PayPalCsvParser())->parse("Buchungsdatum;Betrag\n01.12.2026;5,00\n");
	}
}
