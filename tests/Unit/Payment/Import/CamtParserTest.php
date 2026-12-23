<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Import;

use OCA\Faktura\Payment\Import\CamtParser;
use OCA\Faktura\Payment\Import\ImportException;
use PHPUnit\Framework\TestCase;

final class CamtParserTest extends TestCase {
	private static function fixture(string $name): string {
		return (string)file_get_contents(__DIR__ . '/../../../Fixtures/payments/' . $name);
	}

	public function testParsesVersion02Statement(): void {
		$statement = (new CamtParser())->parse(self::fixture('camt053_v02.xml'));

		self::assertSame('AT611904300234573201', $statement->accountIban);
		self::assertSame(100000, $statement->openingBalance?->getMinor());
		self::assertSame(214840, $statement->closingBalance?->getMinor());
		self::assertCount(2, $statement->transactions);

		$in = $statement->transactions[0];
		self::assertSame('2026-12-09', $in->bookingDate);
		self::assertSame(120000, $in->amount->getMinor());
		self::assertTrue($in->isIncoming());
		self::assertSame('Müller & Söhne GmbH', $in->counterpartyName);
		self::assertSame('DE89370400440532013000', $in->counterpartyIban);
		self::assertSame('COBADEFFXXX', $in->counterpartyBic);
		self::assertSame('Rechnung RE-2026-0012 Danke', $in->remittanceInfo);
		self::assertNull($in->endToEndId, 'NOTPROVIDED is not a reference');
		self::assertSame('REF-0001', $in->bankReference);
		self::assertSame('camt053', $in->source);

		$out = $statement->transactions[1];
		self::assertSame(-5160, $out->amount->getMinor());
		self::assertSame('Telekom', $out->counterpartyName);
		self::assertSame('RF18539007547034', $out->creditorReference);
		self::assertSame('E2E-4711', $out->endToEndId);
	}

	public function testSkipsPendingEntriesWithWarning(): void {
		$statement = (new CamtParser())->parse(self::fixture('camt053_v02.xml'));
		self::assertCount(1, $statement->warnings);
		self::assertStringContainsString('PDNG', (string)$statement->warnings[0]);
	}

	public function testSplitsBatchBookingsOfVersion08(): void {
		$statement = (new CamtParser())->parse(self::fixture('camt053_v08_batch.xml'));

		self::assertCount(2, $statement->transactions);
		[$a, $b] = $statement->transactions;
		self::assertSame('2026-12-08', $a->bookingDate);
		self::assertSame(30000, $a->amount->getMinor());
		self::assertSame('Alpha OG', $a->counterpartyName);
		self::assertSame('SPIHAT22XXX', $a->counterpartyBic);
		self::assertSame('RE-2026-0003', $a->remittanceInfo);
		self::assertSame('BATCH-77/1', $a->bankReference);
		self::assertSame(5050, $b->amount->getMinor());
		self::assertSame('Beta KG', $b->counterpartyName);
		self::assertSame('BATCH-77/2', $b->bankReference);
		self::assertNotSame($a->fingerprint(), $b->fingerprint());
	}

	public function testRejectsDoctype(): void {
		$this->expectException(ImportException::class);
		(new CamtParser())->parse('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">&e;</Document>');
	}

	/** In UTF-16 the word DOCTYPE does not appear as such in the bytes. */
	public function testRejectsDoctypeInUtf16(): void {
		$xml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x [<!ENTITY e "x">]><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"/>';
		$this->expectException(ImportException::class);
		$this->expectExceptionMessage('DOCTYPE');
		(new CamtParser())->parse((string)mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'));
	}

	public function testRejectsOtherXml(): void {
		$this->expectException(ImportException::class);
		$this->expectExceptionMessage('Not a CAMT');
		(new CamtParser())->parse('<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.03"/>');
	}

	public function testRejectsBrokenXml(): void {
		$this->expectException(ImportException::class);
		(new CamtParser())->parse('<Document');
	}

	public function testSupportsCamt054Notifications(): void {
		$xml = <<<'XML'
			<?xml version="1.0"?>
			<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.054.001.02"><BkToCstmrDbtCdtNtfctn><GrpHdr><MsgId>1</MsgId><CreDtTm>2026-12-09T00:00:00</CreDtTm></GrpHdr>
			<Ntfctn><Id>1</Id><Acct><Id><IBAN>AT611904300234573201</IBAN></Id></Acct>
			<Ntry><Amt Ccy="EUR">10.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>2026-12-09</Dt></BookgDt><AddtlNtryInf>Gutschrift</AddtlNtryInf></Ntry>
			</Ntfctn></BkToCstmrDbtCdtNtfctn></Document>
			XML;
		$statement = (new CamtParser())->parse($xml);
		self::assertCount(1, $statement->transactions);
		self::assertSame('Gutschrift', $statement->transactions[0]->remittanceInfo);
	}
}
