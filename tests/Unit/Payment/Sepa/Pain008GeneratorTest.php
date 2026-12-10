<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Sepa;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Sepa\DirectDebitItem;
use OCA\Faktura\Payment\Sepa\DirectDebitMandate;
use OCA\Faktura\Payment\Sepa\MandateState;
use OCA\Faktura\Payment\Sepa\Pain008Generator;
use OCA\Faktura\Payment\Sepa\Pain008Version;
use OCA\Faktura\Payment\Sepa\PostalAddress;
use OCA\Faktura\Payment\Sepa\Scheme;
use OCA\Faktura\Payment\Sepa\SepaCreditor;
use OCA\Faktura\Payment\Sepa\SepaValidationException;
use OCA\Faktura\Payment\Sepa\SequenceType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Pain008GeneratorTest extends TestCase {
	private const XSD_DIR = __DIR__ . '/../../../Fixtures/xsd/';
	private const CREATED = '2026-12-09T10:00:00';
	private const DATE = '2026-12-15';

	private static function creditor(?string $bic = 'GIBAATWWXXX'): SepaCreditor {
		return new SepaCreditor('Müller & Söhne e.U.', 'AT61 1904 3002 3457 3201', $bic, 'AT61ZZZ01234567890');
	}

	private static function mandate(
		string $reference = 'M-0001',
		string $iban = 'DE89370400440532013000',
		?string $bic = null,
		Scheme $scheme = Scheme::Core,
		string $type = MandateState::TYPE_RECURRING,
		string $state = MandateState::SEQUENCE_FIRST,
		string $status = MandateState::STATUS_ACTIVE,
		string $signedOn = '2026-01-15',
		?string $lastUsedOn = null,
		string $name = 'Jürgen Groß',
	): DirectDebitMandate {
		return new DirectDebitMandate($reference, $signedOn, $name, $iban, $bic, $scheme, $type, $state, $lastUsedOn, $status);
	}

	private static function item(DirectDebitMandate $mandate, int $cents, string $e2e, string $remittance = 'RE-2026-0001', ?SequenceType $seq = null, ?string $date = null, ?PostalAddress $address = null, string $currency = 'EUR'): DirectDebitItem {
		return new DirectDebitItem($mandate, Money::ofMinor($cents, $currency), $e2e, $remittance, $seq, $date, $address);
	}

	/** @return list<DirectDebitItem> mixed batch: 2x FRST, 1x RCUR, 1x OOFF, 1x B2B, 1x later date, 1x CH debtor */
	private static function mixedItems(): array {
		return [
			self::item(self::mandate('M-0001'), 1, 'E2E-1', 'RE-2026-0001'),
			self::item(self::mandate('M-0002', 'AT611904300234573201', 'gibaatww'), 1_234_567_89, 'E2E-2', 'Rechnung RE-2026-0002 für Übungsleiter'),
			self::item(self::mandate('M-0003', state: MandateState::SEQUENCE_RECURRING, lastUsedOn: '2026-11-15'), 50_00, 'E2E-3'),
			self::item(self::mandate('M-0004', type: MandateState::TYPE_ONE_OFF), 99_99, 'E2E-4'),
			self::item(self::mandate('M-0005', scheme: Scheme::B2B, state: MandateState::SEQUENCE_RECURRING), 1000_00, 'E2E-5'),
			self::item(self::mandate('M-0006', state: MandateState::SEQUENCE_RECURRING), 10_00, 'E2E-6', date: '2027-01-04'),
			self::item(
				self::mandate('M-0007', 'CH9300762011623852957', 'UBSWCHZH80A', state: MandateState::SEQUENCE_RECURRING, name: 'Zoë Brändli'),
				20_00, 'E2E-7',
				address: new PostalAddress('CH', 'Zürich', '8001', 'Bahnhofstraße 1'),
			),
		];
	}

	private function generate(array $items, Pain008Version $version = Pain008Version::V08, bool $rcurForFirst = false, ?SepaCreditor $creditor = null, string $msgId = 'MSG-2026-12-09-001'): string {
		return (new Pain008Generator($version, $rcurForFirst))->generate(
			$creditor ?? self::creditor(),
			$msgId,
			self::DATE,
			$items,
			new DateTimeImmutable(self::CREATED),
		);
	}

	private static function assertValidAgainstXsd(string $xml, Pain008Version $version): void {
		$doc = new DOMDocument();
		self::assertTrue($doc->loadXML($xml));
		$previous = libxml_use_internal_errors(true);
		try {
			$valid = $doc->schemaValidate(self::XSD_DIR . $version->value . '.xsd');
			$errors = array_map(static fn ($e) => trim($e->message) . ' (line ' . $e->line . ')', libxml_get_errors());
			libxml_clear_errors();
		} finally {
			libxml_use_internal_errors($previous);
		}
		self::assertTrue($valid, "XSD validation failed:\n" . implode("\n", $errors));
	}

	private static function xpath(string $xml, Pain008Version $version = Pain008Version::V08): DOMXPath {
		$doc = new DOMDocument();
		$doc->loadXML($xml);
		$xp = new DOMXPath($doc);
		$xp->registerNamespace('p', $version->namespaceUri());
		return $xp;
	}

	public static function versionProvider(): array {
		return [
			'pain.008.001.08' => [Pain008Version::V08],
			'pain.008.001.02' => [Pain008Version::V02],
		];
	}

	#[DataProvider('versionProvider')]
	public function testMixedBatchIsValidAgainstOfficialXsd(Pain008Version $version): void {
		$xml = $this->generate(self::mixedItems(), $version);
		self::assertValidAgainstXsd($xml, $version);
		self::assertStringContainsString('xmlns="' . $version->namespaceUri() . '"', $xml);
		$xp = self::xpath($xml, $version);
		$bic = $version === Pain008Version::V08 ? 'BICFI' : 'BIC';
		self::assertSame('GIBAATWWXXX', $xp->evaluate("string(//p:PmtInf[1]/p:CdtrAgt/p:FinInstnId/p:$bic)"));
	}

	#[DataProvider('versionProvider')]
	public function testMandateAmendments(Pain008Version $version): void {
		$state = MandateState::SEQUENCE_RECURRING;
		$items = [
			// same bank (bank code 37040044): original IBAN
			self::item(new DirectDebitMandate('M-A1', '2026-01-15', 'Anna', 'DE62370400440532013001', null, Scheme::Core, MandateState::TYPE_RECURRING, $state, '2026-11-01', MandateState::STATUS_ACTIVE, 'DE89370400440532013000'), 10_00, 'E2E-A1'),
			// other bank: SMNDA
			self::item(new DirectDebitMandate('M-A2', '2026-01-15', 'Bernd', 'AT611904300234573201', null, Scheme::Core, MandateState::TYPE_RECURRING, $state, '2026-11-01', MandateState::STATUS_ACTIVE, 'DE89370400440532013000'), 20_00, 'E2E-A2'),
			self::item(self::mandate('M-A3', state: $state, lastUsedOn: '2026-11-01'), 30_00, 'E2E-A3'),
		];
		$xml = $this->generate($items, $version);
		self::assertValidAgainstXsd($xml, $version);
		$xp = self::xpath($xml, $version);
		$tx = static fn (string $e2e) => "//p:DrctDbtTxInf[p:PmtId/p:EndToEndId='$e2e']/p:DrctDbtTx/p:MndtRltdInf";
		self::assertSame('true', $xp->evaluate('string(' . $tx('E2E-A1') . '/p:AmdmntInd)'));
		self::assertSame('DE89370400440532013000', $xp->evaluate('string(' . $tx('E2E-A1') . '/p:AmdmntInfDtls/p:OrgnlDbtrAcct/p:Id/p:IBAN)'));
		self::assertSame('SMNDA', $xp->evaluate('string(' . $tx('E2E-A2') . '/p:AmdmntInfDtls/p:OrgnlDbtrAgt/p:FinInstnId/p:Othr/p:Id)'));
		self::assertSame(0.0, $xp->evaluate('count(' . $tx('E2E-A3') . '/p:AmdmntInd)'));
	}

	#[DataProvider('versionProvider')]
	public function testReferenceAndCreditorAmendments(Pain008Version $version): void {
		$state = MandateState::SEQUENCE_RECURRING;
		$mandate = static fn (string $ref, ?string $fromIban, ?string $fromRef, ?string $fromCreditor, string $iban = 'DE89370400440532013000') => new DirectDebitMandate(
			$ref, '2026-01-15', 'Anna', $iban, null, Scheme::Core, MandateState::TYPE_RECURRING, $state, '2026-11-01', MandateState::STATUS_ACTIVE,
			$fromIban, null, $fromRef, $fromCreditor);
		$items = [
			self::item($mandate('M-NEU', null, 'M-ALT', null), 10_00, 'E2E-R1'),
			// all three: reference, creditor ID and another bank, in schema order
			self::item($mandate('M-NEU2', 'DE89370400440532013000', 'M-ALT2', 'de98 zzz0 9999 9999 99', 'AT611904300234573201'), 20_00, 'E2E-R2'),
			// creditor ID unchanged (same as the file's): nothing to report
			self::item($mandate('M-3', null, null, 'AT61ZZZ01234567890'), 30_00, 'E2E-R3'),
		];
		$xml = $this->generate($items, $version);
		self::assertValidAgainstXsd($xml, $version);
		$xp = self::xpath($xml, $version);
		$tx = static fn (string $e2e) => "//p:DrctDbtTxInf[p:PmtId/p:EndToEndId='$e2e']/p:DrctDbtTx/p:MndtRltdInf";
		self::assertSame('M-ALT', $xp->evaluate('string(' . $tx('E2E-R1') . '/p:AmdmntInfDtls/p:OrgnlMndtId)'));
		self::assertSame(0.0, $xp->evaluate('count(' . $tx('E2E-R1') . '/p:AmdmntInfDtls/p:OrgnlCdtrSchmeId)'));
		self::assertSame('M-ALT2', $xp->evaluate('string(' . $tx('E2E-R2') . '/p:AmdmntInfDtls/p:OrgnlMndtId)'));
		self::assertSame('DE98ZZZ09999999999', $xp->evaluate('string(' . $tx('E2E-R2') . '/p:AmdmntInfDtls/p:OrgnlCdtrSchmeId/p:Id/p:PrvtId/p:Othr/p:Id)'));
		self::assertSame('SEPA', $xp->evaluate('string(' . $tx('E2E-R2') . '/p:AmdmntInfDtls/p:OrgnlCdtrSchmeId/p:Id/p:PrvtId/p:Othr/p:SchmeNm/p:Prtry)'));
		self::assertSame('SMNDA', $xp->evaluate('string(' . $tx('E2E-R2') . '/p:AmdmntInfDtls/p:OrgnlDbtrAgt/p:FinInstnId/p:Othr/p:Id)'));
		self::assertSame(0.0, $xp->evaluate('count(' . $tx('E2E-R3') . '/p:AmdmntInd)'));
	}

	public function testRejectsInvalidOriginalReference(): void {
		$mandate = new DirectDebitMandate('M-1', '2026-01-15', 'Anna', 'DE89370400440532013000', null, Scheme::Core, MandateState::TYPE_RECURRING,
			MandateState::SEQUENCE_RECURRING, '2026-11-01', MandateState::STATUS_ACTIVE, amendedFromReference: 'M ALT');
		$this->expectException(SepaValidationException::class);
		$this->generate([self::item($mandate, 10_00, 'E2E-1')]);
	}

	public function testXsdValidationDetectsBrokenFiles(): void {
		// Guards against a silently passing validation helper
		$xml = preg_replace('#<SeqTp>FRST</SeqTp>#', '<SeqTp>FIRST</SeqTp>', $this->generate(self::mixedItems()), 1);
		self::assertStringContainsString('FIRST', (string)$xml);
		$doc = new DOMDocument();
		$doc->loadXML((string)$xml);
		$previous = libxml_use_internal_errors(true);
		self::assertFalse($doc->schemaValidate(self::XSD_DIR . 'pain.008.001.08.xsd'));
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
	}

	public function testGroupingAndTotals(): void {
		$xp = self::xpath($this->generate(self::mixedItems()));

		self::assertSame('MSG-2026-12-09-001', $xp->evaluate('string(//p:GrpHdr/p:MsgId)'));
		self::assertSame(self::CREATED, $xp->evaluate('string(//p:GrpHdr/p:CreDtTm)'));
		self::assertSame('7', $xp->evaluate('string(//p:GrpHdr/p:NbOfTxs)'));
		// 0.01 + 1234567.89 + 50.00 + 99.99 + 1000.00 + 10.00 + 20.00
		self::assertSame('1235747.89', $xp->evaluate('string(//p:GrpHdr/p:CtrlSum)'));

		$blocks = [];
		foreach ($xp->query('//p:PmtInf') as $pmtInf) {
			$blocks[] = implode(' ', [
				$xp->evaluate('string(p:PmtInfId)', $pmtInf),
				$xp->evaluate('string(p:ReqdColltnDt)', $pmtInf),
				$xp->evaluate('string(p:PmtTpInf/p:LclInstrm/p:Cd)', $pmtInf),
				$xp->evaluate('string(p:PmtTpInf/p:SeqTp)', $pmtInf),
				$xp->evaluate('string(p:NbOfTxs)', $pmtInf),
				$xp->evaluate('string(p:CtrlSum)', $pmtInf),
				implode(',', array_map(static fn ($n) => $n->textContent, iterator_to_array($xp->query('p:DrctDbtTxInf/p:PmtId/p:EndToEndId', $pmtInf)))),
			]);
		}
		self::assertSame([
			'MSG-2026-12-09-001-1 2026-12-15 CORE FRST 2 1234567.90 E2E-1,E2E-2',
			'MSG-2026-12-09-001-2 2026-12-15 CORE RCUR 2 70.00 E2E-3,E2E-7',
			'MSG-2026-12-09-001-3 2026-12-15 CORE OOFF 1 99.99 E2E-4',
			'MSG-2026-12-09-001-4 2026-12-15 B2B RCUR 1 1000.00 E2E-5',
			'MSG-2026-12-09-001-5 2027-01-04 CORE RCUR 1 10.00 E2E-6',
		], $blocks);
	}

	public function testRecurringMayReplaceFirst(): void {
		$xp = self::xpath($this->generate(self::mixedItems(), rcurForFirst: true));
		self::assertSame(0.0, $xp->evaluate("count(//p:SeqTp[.='FRST'])"));
		self::assertSame('CORE RCUR 4', $xp->evaluate('string(//p:PmtInf[1]/p:PmtTpInf/p:LclInstrm/p:Cd)') . ' '
			. $xp->evaluate('string(//p:PmtInf[1]/p:PmtTpInf/p:SeqTp)') . ' '
			. $xp->evaluate('string(//p:PmtInf[1]/p:NbOfTxs)'));
	}

	public function testExplicitSequenceTypeOverridesDerivedOne(): void {
		$items = [self::item(self::mandate(), 100, 'E2E-1', seq: SequenceType::Final)];
		$xp = self::xpath($this->generate($items));
		self::assertSame('FNAL', $xp->evaluate('string(//p:SeqTp)'));
	}

	public function testTransliterationAndTransactionDetails(): void {
		$xml = $this->generate(self::mixedItems());
		$xp = self::xpath($xml);
		self::assertSame('Mueller + Soehne e.U.', $xp->evaluate('string(//p:GrpHdr/p:InitgPty/p:Nm)'));
		self::assertSame('Mueller + Soehne e.U.', $xp->evaluate('string(//p:PmtInf[1]/p:Cdtr/p:Nm)'));
		self::assertSame('AT611904300234573201', $xp->evaluate('string(//p:PmtInf[1]/p:CdtrAcct/p:Id/p:IBAN)'));
		self::assertSame('AT61ZZZ01234567890', $xp->evaluate('string(//p:PmtInf[1]/p:CdtrSchmeId/p:Id/p:PrvtId/p:Othr/p:Id)'));
		self::assertSame('SLEV', $xp->evaluate('string(//p:PmtInf[1]/p:ChrgBr)'));

		$tx = $xp->query("//p:DrctDbtTxInf[p:PmtId/p:EndToEndId='E2E-2']")->item(0);
		self::assertSame('1234567.89', $xp->evaluate('string(p:InstdAmt)', $tx));
		self::assertSame('EUR', $xp->evaluate('string(p:InstdAmt/@Ccy)', $tx));
		self::assertSame('M-0002', $xp->evaluate('string(p:DrctDbtTx/p:MndtRltdInf/p:MndtId)', $tx));
		self::assertSame('2026-01-15', $xp->evaluate('string(p:DrctDbtTx/p:MndtRltdInf/p:DtOfSgntr)', $tx));
		self::assertSame('GIBAATWW', $xp->evaluate('string(p:DbtrAgt/p:FinInstnId/p:BICFI)', $tx));
		self::assertSame('Juergen Gross', $xp->evaluate('string(p:Dbtr/p:Nm)', $tx));
		self::assertSame('Rechnung RE-2026-0002 fuer Uebungsleiter', $xp->evaluate('string(p:RmtInf/p:Ustrd)', $tx));

		$tx = $xp->query("//p:DrctDbtTxInf[p:PmtId/p:EndToEndId='E2E-1']")->item(0);
		self::assertSame('0.01', $xp->evaluate('string(p:InstdAmt)', $tx));
		self::assertSame('NOTPROVIDED', $xp->evaluate('string(p:DbtrAgt/p:FinInstnId/p:Othr/p:Id)', $tx));

		$tx = $xp->query("//p:DrctDbtTxInf[p:PmtId/p:EndToEndId='E2E-7']")->item(0);
		self::assertSame('Zoe Braendli', $xp->evaluate('string(p:Dbtr/p:Nm)', $tx));
		self::assertSame('Bahnhofstrasse 1|8001|Zuerich|CH', implode('|', [
			$xp->evaluate('string(p:Dbtr/p:PstlAdr/p:StrtNm)', $tx),
			$xp->evaluate('string(p:Dbtr/p:PstlAdr/p:PstCd)', $tx),
			$xp->evaluate('string(p:Dbtr/p:PstlAdr/p:TwnNm)', $tx),
			$xp->evaluate('string(p:Dbtr/p:PstlAdr/p:Ctry)', $tx),
		]));

		// Only the basic Latin set remains in text content
		self::assertDoesNotMatchRegularExpression('/[^\x09\x0A\x0D\x20-\x7E]/', $xml);
	}

	public function testCreditorWithoutBicAndLengthLimits(): void {
		$items = [self::item(
			self::mandate(name: str_repeat('Ä', 60)),
			100,
			str_repeat('E', 35),
			str_repeat('Rechnung ', 30),
		)];
		$xml = $this->generate($items, creditor: self::creditor(null), msgId: str_repeat('M', 35));
		self::assertValidAgainstXsd($xml, Pain008Version::V08);
		$xp = self::xpath($xml);
		self::assertSame('NOTPROVIDED', $xp->evaluate('string(//p:CdtrAgt/p:FinInstnId/p:Othr/p:Id)'));
		self::assertSame(70, strlen($xp->evaluate('string(//p:Dbtr/p:Nm)')));
		self::assertLessThanOrEqual(140, strlen($xp->evaluate('string(//p:Ustrd)')));
		self::assertSame(35, strlen($xp->evaluate('string(//p:PmtInfId)')));
		self::assertStringEndsWith('-1', $xp->evaluate('string(//p:PmtInfId)'));
	}

	public function testEmptyRemittanceOmitsRmtInf(): void {
		$xml = $this->generate([self::item(self::mandate(), 100, 'E2E-1', '')]);
		self::assertValidAgainstXsd($xml, Pain008Version::V08);
		self::assertSame(0.0, self::xpath($xml)->evaluate('count(//p:RmtInf)'));
	}

	public static function rejectionProvider(): array {
		return [
			'non-EUR' => [fn () => [self::item(self::mandate(), 100, 'E2E-1', currency: 'CHF')], 'EUR'],
			'zero amount' => [fn () => [self::item(self::mandate(), 0, 'E2E-1')], 'positive'],
			'negative amount' => [fn () => [self::item(self::mandate(), -100, 'E2E-1')], 'positive'],
			'amount above EPC maximum' => [fn () => [self::item(self::mandate(), 100_000_000_000, 'E2E-1')], 'exceeds'],
			'revoked mandate' => [fn () => [self::item(self::mandate(status: MandateState::STATUS_REVOKED), 100, 'E2E-1')], 'revoked'],
			'expired status' => [fn () => [self::item(self::mandate(status: MandateState::STATUS_EXPIRED), 100, 'E2E-1')], 'expired'],
			'expired by 36 months without use' => [fn () => [self::item(self::mandate(signedOn: '2020-01-01', lastUsedOn: '2023-12-14', state: MandateState::SEQUENCE_RECURRING), 100, 'E2E-1')], 'expired'],
			'used one-off mandate' => [fn () => [self::item(self::mandate(type: MandateState::TYPE_ONE_OFF, state: MandateState::SEQUENCE_FINAL), 100, 'E2E-1')], 'final'],
			'OOFF on recurring mandate' => [fn () => [self::item(self::mandate(), 100, 'E2E-1', seq: SequenceType::OneOff)], 'does not match'],
			'RCUR on one-off mandate' => [fn () => [self::item(self::mandate(type: MandateState::TYPE_ONE_OFF), 100, 'E2E-1', seq: SequenceType::Recurring)], 'does not match'],
			'invalid IBAN' => [fn () => [self::item(self::mandate(iban: 'DE00370400440532013000'), 100, 'E2E-1')], 'IBAN'],
			'invalid BIC' => [fn () => [self::item(self::mandate(bic: 'COBADEF'), 100, 'E2E-1')], 'BIC'],
			'non-EEA without BIC' => [fn () => [self::item(self::mandate(iban: 'CH9300762011623852957'), 100, 'E2E-1', address: new PostalAddress('CH', 'Bern'))], 'BIC is required'],
			'non-EEA without address' => [fn () => [self::item(self::mandate(iban: 'CH9300762011623852957', bic: 'UBSWCHZH80A'), 100, 'E2E-1')], 'address is required'],
			'EndToEndId too long' => [fn () => [self::item(self::mandate(), 100, str_repeat('E', 36))], 'EndToEndId'],
			'EndToEndId with space' => [fn () => [self::item(self::mandate(), 100, 'E2E 1')], 'EndToEndId'],
			'duplicate EndToEndId' => [fn () => [self::item(self::mandate('M-1'), 100, 'E2E-1'), self::item(self::mandate('M-2'), 100, 'E2E-1')], 'Duplicate'],
			'mandate reference with umlaut' => [fn () => [self::item(self::mandate('MÜLLER-1'), 100, 'E2E-1')], 'mandate reference'],
			'collection date in the past' => [fn () => [self::item(self::mandate(), 100, 'E2E-1', date: '2026-12-08')], 'past'],
			'mandate signed after collection' => [fn () => [self::item(self::mandate(signedOn: '2026-12-20'), 100, 'E2E-1')], 'signed after'],
			'debtor name not representable' => [fn () => [self::item(self::mandate(name: 'Ελλάδα'), 100, 'E2E-1')], 'Name'],
			'no items' => [fn () => [], 'at least one'],
		];
	}

	#[DataProvider('rejectionProvider')]
	public function testRejections(callable $items, string $messagePart): void {
		try {
			$this->generate($items());
			self::fail('Expected rejection');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString($messagePart, $e->getMessage());
		}
	}

	public function testRejectsTypedExceptionForBusinessRules(): void {
		$this->expectException(SepaValidationException::class);
		$this->generate([self::item(self::mandate(status: MandateState::STATUS_REVOKED), 100, 'E2E-1')]);
	}

	public function testRejectsInvalidMessageId(): void {
		$this->expectException(SepaValidationException::class);
		$this->generate([self::item(self::mandate(), 100, 'E2E-1')], msgId: 'MSG/');
	}

	public function testRejectsInvalidCreditor(): void {
		$this->expectException(\InvalidArgumentException::class);
		new SepaCreditor('Firma', 'AT611904300234573201', null, 'AT00ZZZ01234567890');
	}

	public function testOldSchemaRejectsBicOnlyValidSince2014(): void {
		$items = [self::item(self::mandate(bic: '1BANDEFF'), 100, 'E2E-1')];
		self::assertValidAgainstXsd($this->generate($items), Pain008Version::V08);
		$this->expectException(SepaValidationException::class);
		$this->generate($items, Pain008Version::V02);
	}
}
