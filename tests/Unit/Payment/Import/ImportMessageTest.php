<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Import;

use OCA\Faktura\Payment\Import\CsvColumnMapping;
use OCA\Faktura\Payment\Import\CsvStatementParser;
use OCA\Faktura\Payment\Import\ImportException;
use OCA\Faktura\Payment\Import\ImportMessage;
use OCA\Faktura\Payment\Import\InvalidValueException;
use OCA\Faktura\Service\ImportMessageTranslator;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

final class ImportMessageTest extends TestCase {
	/** Fake IL10N with a tiny German dictionary, like Nextcloud's L10N::t (vsprintf on the translation). */
	private function translator(): ImportMessageTranslator {
		$de = [
			'Line %1$s skipped: %2$s' => 'Zeile %1$s übersprungen: %2$s',
			'Invalid amount "%1$s"' => 'Ungültiger Betrag „%1$s“',
			'Column "%1$s" (for %2$s) was not found in the header.' => 'Die Spalte „%1$s“ (für %2$s) wurde in der Überschriftenzeile nicht gefunden.',
			'Payment reference' => 'Verwendungszweck',
		];
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $params = []) => vsprintf($de[$text] ?? $text, $params));
		return new ImportMessageTranslator($l);
	}

	public function testRendersEnglishByDefault(): void {
		$message = new ImportMessage('Line %1$s skipped: %2$s', [4, new ImportMessage('Invalid amount "%1$s"', ['x'])]);
		self::assertSame('Line 4 skipped: Invalid amount "x"', (string)$message);
	}

	public function testTranslatesNestedMessages(): void {
		$csv = "Datum;Betrag\n01.12.2026;5,00\n02.12.2026;abc\n";
		$statement = (new CsvStatementParser())->parse($csv, new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag']));
		self::assertSame(['Zeile 3 übersprungen: Ungültiger Betrag „abc“'], $this->translator()->translateAll($statement->warnings));
	}

	public function testTranslatesExceptions(): void {
		try {
			(new CsvStatementParser())->parse("Datum;Betrag\n", new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag', 'remittance' => 'Text']));
			self::fail('exception expected');
		} catch (ImportException $e) {
			self::assertSame('Column "Text" (for Payment reference) was not found in the header.', $e->getMessage());
			self::assertSame('Die Spalte „Text“ (für Verwendungszweck) wurde in der Überschriftenzeile nicht gefunden.', $this->translator()->exception($e));
		}
		self::assertSame('Unbekannt', $this->translator()->exception(new \RuntimeException('Unbekannt')));
	}

	public function testMappingErrorsAreTranslatable(): void {
		try {
			new CsvColumnMapping(['bookingDate' => 'A', 'nonsense' => 'B', 'amount' => 'C']);
			self::fail('exception expected');
		} catch (InvalidValueException $e) {
			self::assertSame('Unknown CSV field: %1$s', $e->importMessage->template);
			self::assertSame('Unknown CSV field: nonsense', $e->getMessage());
		}
	}

	public function testRoundTripsThroughJsonAndAcceptsLegacyStrings(): void {
		$message = new ImportMessage('Line %1$s skipped: %2$s', [4, new ImportMessage('Invalid amount "%1$s"', ['x'])]);
		$decoded = ImportMessage::fromArray(json_decode((string)json_encode($message), true));
		self::assertEquals($message, $decoded);
		self::assertSame('old warning 100%', ImportMessage::fromArray('old warning 100%')->render());
	}
}
