<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

use OCA\Faktura\EInvoice\CiiXmlBuilder;
use OCA\Faktura\EInvoice\EInvoiceRenderer;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCA\Faktura\Expense\LimitedPdfParser;
use OCA\Faktura\Tests\Unit\EInvoice\InvoiceFixtures;
use OCA\Faktura\Vendor\Dompdf\Dompdf;
use OCA\Faktura\Vendor\Smalot\PdfParser\Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InboundInvoiceReaderTest extends TestCase {
	private InboundInvoiceReader $reader;
	private EInvoiceRenderer $renderer;

	protected function setUp(): void {
		$this->reader = new InboundInvoiceReader();
		$this->renderer = new EInvoiceRenderer(new CiiXmlBuilder(), new InvoicePdfRenderer(sys_get_temp_dir() . '/faktura-test-fonts', InvoiceFixtures::countries()));
	}

	public function testZugferdPdf(): void {
		$pdf = $this->renderer->render(InvoiceFixtures::invoice())->pdf;
		$r = $this->reader->read($pdf);
		$this->assertNotNull($r);
		$this->assertSame('zugferd', $r['format']);
		$this->assertSame('RE-2026-0001', $r['invoiceNumber']);
		$this->assertSame('2026-12-09', $r['issueDate']);
		$this->assertSame('2026-12-23', $r['dueDate']);
		$this->assertSame('Muster IT e.U.', $r['supplierName']);
		$this->assertSame('ATU12345678', $r['supplierVatId']);
		$this->assertSame('AT', $r['supplierCountry']);
		$this->assertSame('transfer', $r['paymentMethod']);
		$this->assertSame('1980.00', $r['total']);
		$this->assertFalse($r['creditNote']);
		$this->assertSame([['amount' => '1650.00', 'vatRate' => '20', 'category' => 'other', 'description' => 'Beratung, Lizenz']], $r['lines']);
		$this->assertSame([], $r['warnings']);
	}

	public function testCiiXmlCreditNoteIsNegative(): void {
		$xml = $this->renderer->render(InvoiceFixtures::invoice('credit_note'))->xml;
		$r = $this->reader->read($xml);
		$this->assertNotNull($r);
		$this->assertSame('cii', $r['format']);
		$this->assertTrue($r['creditNote']);
		$this->assertSame('-1650.00', $r['lines'][0]['amount']);
		$this->assertSame('-1980.00', $r['total']);
		$this->assertSame(['credit_note'], $r['warnings']);
	}

	public function testReverseChargeIsFlagged(): void {
		$xml = $this->renderer->render(InvoiceFixtures::crossBorder('AE'))->xml;
		$r = $this->reader->read($xml);
		$this->assertNotNull($r);
		$this->assertSame('0', $r['lines'][0]['vatRate']);
		$this->assertSame('1200.00', $r['lines'][0]['amount']);
		$this->assertContains('reverse_charge', $r['warnings']);
	}

	public function testUbl(): void {
		$r = $this->reader->read((string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml'));
		$this->assertNotNull($r);
		$this->assertSame('ubl', $r['format']);
		$this->assertSame('2026-4711', $r['invoiceNumber']);
		$this->assertSame('2026-11-28', $r['issueDate']);
		$this->assertSame('2026-12-12', $r['dueDate']);
		$this->assertSame('Bürobedarf Nord GmbH', $r['supplierName']);
		$this->assertSame('DE123456789', $r['supplierVatId']);
		$this->assertSame('DE', $r['supplierCountry']);
		$this->assertSame('206.13', $r['total']);
		$this->assertSame([
			['amount' => '100.00', 'vatRate' => '19', 'category' => 'other', 'description' => 'Toner schwarz, Fachbuch Steuerrecht'],
			['amount' => '81.43', 'vatRate' => '7', 'category' => 'other', 'description' => 'Toner schwarz, Fachbuch Steuerrecht'],
		], $r['lines']);
		$this->assertSame([], $r['warnings']);
	}

	public function testTotalMismatchIsReported(): void {
		$xml = str_replace('206.13', '207.13', (string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml'));
		$this->assertSame(['total_mismatch'], $this->reader->read($xml)['warnings'] ?? null);
	}

	public function testOtherContentIsIgnored(): void {
		$this->assertNull($this->reader->read(''));
		$this->assertNull($this->reader->read('just text'));
		$this->assertNull($this->reader->read('<?xml version="1.0"?><note>hi</note>'));
		$this->assertNull($this->reader->read("%PDF-1.4\n%%EOF"));
		// Plain PDF without embedded invoice
		$dompdf = new Dompdf();
		$dompdf->loadHtml('<p>Kassenbon</p>');
		$dompdf->render();
		$this->assertNull($this->reader->read((string)$dompdf->output()));
	}

	/** In UTF-16 the word DOCTYPE does not appear as such in the bytes. */
	public function testDoctypeInUtf16IsRejected(): void {
		$xml = '<?xml version="1.0" encoding="UTF-16"?>%s<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"/>';
		$reader = new InboundInvoiceReader();
		$this->assertNotNull($reader->read((string)mb_convert_encoding(sprintf($xml, ''), 'UTF-16LE', 'UTF-8')));
		$this->assertNull($reader->read((string)mb_convert_encoding(sprintf($xml, '<!DOCTYPE Invoice [<!ENTITY a "b">]>'), 'UTF-16LE', 'UTF-8')));
	}

	/** A small file that unpacks to more than the memory must not end the background job. */
	public function testPdfBombIsNotUnpacked(): void {
		$bomb = TestPdf::bomb(' ', 64);
		$before = memory_get_usage();
		memory_reset_peak_usage();
		$this->assertNull((new InboundInvoiceReader())->read(TestPdf::page([$bomb, $bomb, $bomb, $bomb])));
		$this->assertLessThan(100 << 20, memory_get_peak_usage() - $before);
		LimitedPdfParser::text(TestPdf::page([$bomb, $bomb]), $cut);
		$this->assertTrue($cut);
		// The list of pages may be in the part left out
		$cut = $error = null;
		try {
			LimitedPdfParser::text(str_replace('/Type /', '/Some /', TestPdf::page([$bomb])), $cut);
		} catch (\Exception $error) {
		}
		$this->assertNotNull($error);
		$this->assertTrue($cut);
	}

	public function testTextOfPdfIsLimited(): void {
		$invoice = (new InvoicePdfRenderer(sys_get_temp_dir() . '/faktura-test-fonts', InvoiceFixtures::countries()))->render(InvoiceFixtures::invoice());
		$this->assertSame(trim((new Parser())->parseContent($invoice)->getText()), LimitedPdfParser::text($invoice, $cut));
		$this->assertFalse($cut);
		$text = (string)gzcompress('BT /F1 12 Tf (Rechnung 123) Tj ET');
		$this->assertSame('Rechnung 123', LimitedPdfParser::text(TestPdf::page([$text])));

		$before = memory_get_usage();
		memory_reset_peak_usage();
		$this->assertSame('', LimitedPdfParser::text(TestPdf::page([TestPdf::bomb('q ', 5)]), $cut), 'small when unpacked, but not when read');
		$this->assertTrue($cut);
		// The same part listed many times
		$this->assertSame('', LimitedPdfParser::text(TestPdf::page([TestPdf::bomb('q ', 1)], 30), $cut));
		$this->assertTrue($cut);
		$this->assertLessThan(100 << 20, memory_get_peak_usage() - $before);
	}

	/** @return iterable<string, array{int, string}> */
	public static function scans(): iterable {
		foreach ([1, 2, 5] as $pages) {
			yield "$pages pages" => [$pages, '/Type /XObject'];
			yield "$pages pages, images without the optional type" => [$pages, ''];
		}
	}

	/** The images are not read and must not use up the limit. */
	#[DataProvider('scans')]
	public function testScannedPagesKeepTextAndEInvoice(int $pages, string $type): void {
		$pdf = TestPdf::scan($pages, $type, $this->renderer->render(InvoiceFixtures::invoice())->xml);
		$this->assertSame('RE-2026-0001', $this->reader->read($pdf)['invoiceNumber'] ?? null);
		$this->assertSame(implode("\n\n", array_map(static fn (int $i): string => "Seite $i", range(1, $pages))), LimitedPdfParser::text($pdf, $cut));
		$this->assertFalse($cut);
	}

	public function testDoctypeIsRejected(): void {
		$xml = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>'
			. '<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100">&e;</rsm:CrossIndustryInvoice>';
		$this->assertNull($this->reader->read($xml));
	}

	/** @return array<string, array{string}> */
	public static function tooManyValues(): array {
		return [
			'objects in an object stream' => [TestPdf::objectStream(300000, '<<>> ')],
			'object stream with an escaped name' => [TestPdf::objectStream(300000, '<<>> ', 'Obj#53tm')],
			'numbers in a list' => [TestPdf::values(2000000)],
			'list of objects' => [TestPdf::objectList(4000000)],
			'table of objects' => [TestPdf::objectTable(3000000)],
			'table for every change' => [TestPdf::changes(1000)],
			'list of objects below the limit for a stream' => [TestPdf::objectList(1000000)],
		];
	}

	/** Every value becomes a PHP object: a PDF of a few KB could need more than the memory. */
	#[DataProvider('tooManyValues')]
	public function testPdfWithTooManyValuesIsNotRead(string $pdf): void {
		$before = memory_get_usage();
		memory_reset_peak_usage();
		$this->assertNull((new InboundInvoiceReader())->read($pdf));
		$cut = false;
		try {
			LimitedPdfParser::text($pdf, $cut);
			$this->fail('Was read');
		} catch (\Exception) {
		}
		$this->assertTrue($cut);
		$this->assertLessThan(150 << 20, memory_get_peak_usage() - $before);
	}

	public function testPdfThatWasChangedOftenIsRead(): void {
		try {
			LimitedPdfParser::text(TestPdf::changes(300), $cut);
		} catch (\Exception $e) {
			$this->assertSame('Missing catalog.', $e->getMessage(), 'read up to the pages, which this file does not have');
		}
		$this->assertFalse($cut);
	}

	/** The memory for the elements is not counted by PHP. */
	public function testXmlWithTooManyElementsIsNotRead(): void {
		$xml = '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2">%s</Invoice>';
		$this->assertNotNull($this->reader->read(sprintf($xml, str_repeat('<a/>', 100000))));
		$this->assertNull($this->reader->read(sprintf($xml, str_repeat('<a/>', 1100000))));
	}

	/**
	 * @param list<array{string, string, string}|array{string, string, string, string}> $items name, net, rate, line status
	 * @param list<array{string, string, string}> $taxes basis, tax, rate
	 * @param string $header allowances and charges of the document
	 */
	private static function cii(array $items, array $taxes, string $header = '', string $type = '380', string $category = 'S'): string {
		$lines = $breakdown = '';
		foreach ($items as $item) {
			$status = isset($item[3]) ? "<ram:LineStatusReasonCode>$item[3]</ram:LineStatusReasonCode>" : '';
			$lines .= "<ram:IncludedSupplyChainTradeLineItem><ram:AssociatedDocumentLineDocument>$status</ram:AssociatedDocumentLineDocument>"
				. "<ram:SpecifiedTradeProduct><ram:Name>$item[0]</ram:Name></ram:SpecifiedTradeProduct><ram:SpecifiedLineTradeSettlement>"
				. "<ram:ApplicableTradeTax><ram:CategoryCode>$category</ram:CategoryCode><ram:RateApplicablePercent>$item[2]</ram:RateApplicablePercent></ram:ApplicableTradeTax>"
				. "<ram:SpecifiedTradeSettlementLineMonetarySummation><ram:LineTotalAmount>$item[1]</ram:LineTotalAmount></ram:SpecifiedTradeSettlementLineMonetarySummation>"
				. '</ram:SpecifiedLineTradeSettlement></ram:IncludedSupplyChainTradeLineItem>';
		}
		foreach ($taxes as [$basis, $tax, $rate]) {
			$breakdown .= "<ram:ApplicableTradeTax><ram:CalculatedAmount>$tax</ram:CalculatedAmount><ram:BasisAmount>$basis</ram:BasisAmount>"
				. "<ram:CategoryCode>$category</ram:CategoryCode><ram:RateApplicablePercent>$rate</ram:RateApplicablePercent></ram:ApplicableTradeTax>";
		}
		return '<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"'
			. ' xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100" xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100">'
			. "<rsm:ExchangedDocument><ram:TypeCode>$type</ram:TypeCode></rsm:ExchangedDocument><rsm:SupplyChainTradeTransaction>$lines"
			. "<ram:ApplicableHeaderTradeSettlement>$breakdown$header</ram:ApplicableHeaderTradeSettlement></rsm:SupplyChainTradeTransaction></rsm:CrossIndustryInvoice>";
	}

	/** @return array<string, mixed> */
	private function positions(string $xml): array {
		$positions = $this->reader->read($xml)['positions'] ?? null;
		$this->assertIsArray($positions);
		return $positions;
	}

	public function testPositionsOfAnInvoice(): void {
		$this->assertSame([
			'totals' => ['30.00'],
			'items' => [
				['line' => 0, 'kind' => 'item', 'description' => 'Domain', 'amount' => '10.00', 'vatRate' => '19', 'tax' => '1.90'],
				['line' => 0, 'kind' => 'item', 'description' => 'Domain', 'amount' => '20.00', 'vatRate' => '19', 'tax' => '3.80'],
			],
			'problem' => null,
		], $this->positions(self::cii([['Domain', '10.00', '19.00'], ['Domain', '20.00', '19.00']], [['30.00', '5.70', '19']])));

		$ubl = $this->positions((string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml'));
		$this->assertSame(['100.00', '81.43'], $ubl['totals']);
		$this->assertSame([[0, 'Toner schwarz', '100.00', '19', '19.00'], [1, 'Fachbuch Steuerrecht', '81.43', '7', '5.70']],
			array_map(static fn (array $i): array => [$i['line'], $i['description'], $i['amount'], $i['vatRate'], $i['tax']], $ubl['items']));
	}

	/** 3 × 0.07 at 19 %: 0.01 each, but 0.04 on the invoice. */
	public function testVatOfThePositionsAddsUpToThatOfTheInvoice(): void {
		$items = [['A', '0.07', '19'], ['B', '0.07', '19'], ['C', '0.07', '19']];
		$this->assertSame(['0.02', '0.01', '0.01'], array_column($this->positions(self::cii($items, [['0.21', '0.04', '19']]))['items'], 'tax'));
		$items = [['A', '0.13', '20'], ['B', '0.13', '20'], ['C', '0.14', '20']];
		$this->assertSame(['0.02', '0.03', '0.03'], array_column($this->positions(self::cii($items, [['0.40', '0.08', '20']]))['items'], 'tax'));
		$this->assertSame(['-0.02', '-0.03', '-0.03'], array_column($this->positions(self::cii($items, [['0.40', '0.08', '20']], type: '381'))['items'], 'tax'));
		// Not a matter of rounding
		$this->assertSame('mismatch', $this->positions(self::cii($items, [['0.40', '0.18', '20']]))['problem']);
	}

	public function testAllowancesAndChargesOfTheDocumentArePositions(): void {
		$charge = static fn (string $is, string $amount, string $reason): string => "<ram:SpecifiedTradeAllowanceCharge><ram:ChargeIndicator><udt:Indicator>$is</udt:Indicator></ram:ChargeIndicator>"
			. "<ram:ActualAmount>$amount</ram:ActualAmount>$reason<ram:CategoryTradeTax><ram:CategoryCode>S</ram:CategoryCode><ram:RateApplicablePercent>19</ram:RateApplicablePercent></ram:CategoryTradeTax></ram:SpecifiedTradeAllowanceCharge>";
		$shipping = '<ram:SpecifiedLogisticsServiceCharge><ram:Description>Versand</ram:Description><ram:AppliedAmount>5.00</ram:AppliedAmount>'
			. '<ram:AppliedTradeTax><ram:CategoryCode>S</ram:CategoryCode><ram:RateApplicablePercent>19</ram:RateApplicablePercent></ram:AppliedTradeTax></ram:SpecifiedLogisticsServiceCharge>';
		$xml = self::cii([['A', '60.00', '19'], ['B', '40.00', '19']], [['97.00', '18.43', '19']],
			$charge('false', '10.00', '') . $charge('true', '2.00', '<ram:Reason>Verpackung</ram:Reason>') . $shipping);
		$this->assertSame([['item', 'A', '60.00'], ['item', 'B', '40.00'], ['allowance', '', '-10.00'], ['charge', 'Verpackung', '2.00'], ['charge', 'Versand', '5.00']],
			array_map(static fn (array $i): array => [$i['kind'], $i['description'], $i['amount']], $this->positions($xml)['items']));

		$ubl = (string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml');
		$ubl = str_replace('<cbc:TaxableAmount currencyID="EUR">100.00', '<cbc:TaxableAmount currencyID="EUR">90.00', str_replace('>19.00<', '>17.10<', $ubl));
		$this->assertSame('mismatch', $this->positions($ubl)['problem'], 'the discount is missing');
		$ubl = str_replace('<cac:TaxTotal>', '<cac:AllowanceCharge><cbc:ChargeIndicator>false</cbc:ChargeIndicator><cbc:AllowanceChargeReason>Treue</cbc:AllowanceChargeReason><cbc:Amount>10.00</cbc:Amount>'
			. '<cac:TaxCategory><cbc:ID>S</cbc:ID><cbc:Percent>19</cbc:Percent></cac:TaxCategory></cac:AllowanceCharge><cac:TaxTotal>', $ubl);
		$this->assertSame([0, 'allowance', 'Treue', '-10.00', '19', '-1.90'], array_values($this->positions($ubl)['items'][2]));
	}

	public function testPositionsThatCannotBeUsed(): void {
		$two = [['A', '10.00', '19'], ['B', '20.00', '19']];
		$this->assertSame(['totals' => ['31.00'], 'items' => [], 'problem' => 'mismatch'], $this->positions(self::cii($two, [['31.00', '5.89', '19']])));
		$this->assertSame('mismatch', $this->positions(self::cii([['A', '10.00', '19'], ['B', '20.00', '7']], [['30.00', '5.70', '19']]))['problem'], 'a rate the breakdown does not have');
		$this->assertSame('mismatch', $this->positions(self::cii([['A', '10.00', '19'], ['B', '', '19']], [['10.00', '1.90', '19']]))['problem'], 'no amount');
		$this->assertSame('too_many', $this->positions(self::cii(array_fill(0, 51, ['A', '1.00', '19']), [['51.00', '9.69', '19']]))['problem']);
		$this->assertNull($this->positions(self::cii(array_fill(0, 50, ['A', '1.00', '19']), [['50.00', '9.50', '19']]))['problem']);
		// Nothing to split
		$this->assertNull($this->reader->read(self::cii([['A', '10.00', '19']], [['10.00', '1.90', '19']]))['positions'] ?? null);
	}

	/** Headings repeat the sum of their lines, and lines without an amount are only text. */
	public function testHeadingsAndTextAreNoPositions(): void {
		$items = [['Paket', '30.00', '19', 'GROUP'], ['A', '10.00', '19', 'DETAIL'], ['B', '20.00', '19'], ['Hinweis', '0.00', '19'], ['C', '5.00', '19', 'INFORMATION']];
		$this->assertSame(['A', 'B'], array_column($this->positions(self::cii($items, [['30.00', '5.70', '19']]))['items'], 'description'));
	}

	public function testPositionsWithoutVat(): void {
		$items = $this->positions(self::cii([['A', '10.00', '0'], ['B', '20.00', '0']], [['30.00', '0.00', '0']], category: 'AE'))['items'];
		$this->assertSame(['0', '0'], array_column($items, 'vatRate'));
		$this->assertSame(['0.00', '0.00'], array_column($items, 'tax'));
	}
}
