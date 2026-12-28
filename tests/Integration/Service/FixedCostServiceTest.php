<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\BankEntry;
use OCA\Faktura\Db\BankEntryMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\FixedCostMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCA\Faktura\Migration\Version001391Date20261226130000;
use OCA\Faktura\Recurring\Schedule;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ExpenseImportService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\FixedCostService;
use OCA\Faktura\Tests\Integration\LocalClock;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FixedCostServiceTest extends TestCase {
	private const TABLES = ['faktura_expense_lines', 'faktura_expenses', 'faktura_fixed_costs', 'faktura_bank_entries',
		'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-fixedcost-test';

	private FixedCostService $fixedCosts;
	private ExpenseMapper $expenses;
	private int $companyId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->fixedCosts = Server::get(FixedCostService::class);
		$this->expenses = Server::get(ExpenseMapper::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'iban' => 'AT611904300234573201',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node->getName() === 'Faktura' || str_starts_with($node->getName(), 'fc-receipt')) {
				$node->delete();
			}
		}
	}

	private static function day(string $modify): string {
		return LocalClock::date('Y-m-d', $modify);
	}

	/** Due day of the latest past period: about 10 days ago, never after the 28th. */
	private static function second(int $plusDays = 0): string {
		$d = new DateTimeImmutable(self::day('-10 days'));
		if ((int)$d->format('j') > 28) {
			$d = $d->setDate((int)$d->format('Y'), (int)$d->format('n'), 28);
		}
		return $d->modify(sprintf('%+d days', $plusDays))->format('Y-m-d');
	}

	/** The period before second(): same day one month earlier (the day is at most 28). */
	private static function first(): string {
		return (new DateTimeImmutable(self::second()))->modify('-1 month')->format('Y-m-d');
	}

	/** @return array<string, mixed> */
	private function phone(array $override = []): array {
		return $this->fixedCosts->create(self::USER, $this->companyId, $override + [
			'name' => 'Handy', 'supplierName' => 'A1 Telekom Austria AG', 'supplierVatId' => 'ATU62895905',
			'matchText' => "a1.net\nA1 Telekom", 'counterpartyIban' => 'AT48 3200 0000 1234 5864',
			'frequency' => 'monthly', 'startDate' => self::first(), 'paymentMethod' => 'direct_debit',
			'amountsAreGross' => true,
			'lines' => [['category' => 'telecom', 'description' => 'Handy {month}', 'amount' => '29.90', 'vatRate' => '20', 'privatePercent' => '20']],
		]);
	}

	private function file(string $name = 'fc-receipt.pdf'): File {
		return Server::get(IRootFolder::class)->getUserFolder(self::USER)->newFile($name, "%PDF-1.4\n% receipt " . bin2hex(random_bytes(4)) . "\n");
	}

	/** @return list<Expense> */
	private function drafts(int $fixedCostId): array {
		return $this->expenses->findByFixedCost($this->companyId, $fixedCostId);
	}

	public function testValidatesTheTemplate(): void {
		try {
			$this->fixedCosts->create(self::USER, $this->companyId, ['supplierName' => '', 'startDate' => 'x', 'lines' => []]);
			self::fail('expected a validation error');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('supplierName', $e->errors);
			self::assertArrayHasKey('startDate', $e->errors);
			self::assertArrayHasKey('lines', $e->errors);
		}
		$fc = $this->phone();
		self::assertSame(2990, $fc['grossTotal']);
		self::assertSame(2990 * 12, $fc['annualGross']);
		self::assertSame('AT483200000012345864', $fc['counterpartyIban']);
	}

	public function testCreatesADraftPerDuePeriodWithoutReceipt(): void {
		$fc = $this->phone();
		$result = $this->fixedCosts->runDue(null, $this->companyId);
		// about 40 days ago and about 10 days ago
		self::assertSame(2, $result['created']);
		self::assertSame(0, $result['booked']);
		$drafts = $this->drafts($fc['id']);
		self::assertCount(2, $drafts);
		foreach ($drafts as $draft) {
			self::assertSame('draft', $draft->getStatus());
			self::assertSame(FixedCostService::STATE_MISSING, $draft->getFixedCostState());
			self::assertSame(2990, $draft->getGrossTotal());
			self::assertNull($draft->getFileId());
		}
		self::assertSame(substr((string)$drafts[0]->getFixedCostDue(), 0, 10), substr((string)$drafts[0]->getPaidOn(), 0, 10));
		$lines = Server::get(ExpenseService::class)->get(self::USER, $this->companyId, (int)$drafts[0]->getId())['lines'];
		self::assertStringNotContainsString('{month}', (string)$lines[0]->getDescription());
		self::assertSame(20_000_000, $lines[0]->getPrivatePercentE6());
		self::assertCount(2, $this->fixedCosts->missingReceipts(self::USER, $this->companyId));

		// A second run creates nothing new
		self::assertSame(0, $this->fixedCosts->runDue(null, $this->companyId)['created']);
	}

	public function testAMatchingReceiptIsAttachedAndBookedAtOnce(): void {
		$fc = $this->phone();
		$this->fixedCosts->runDue(null, $this->companyId);
		$result = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), [
			'supplierName' => 'A1 Telekom Austria AG', 'supplierVatId' => 'ATU62895905', 'invoiceNumber' => 'A1-4711',
			'issueDate' => self::second(-2), 'total' => '29.90', 'warnings' => [],
		]);
		self::assertNotNull($result);
		self::assertTrue($result['booked']);
		$expense = $result['expense'];
		self::assertSame('booked', $expense->getStatus());
		self::assertSame('A1-4711', $expense->getReceiptNumber());
		self::assertNotNull($expense->getNumber());
		// Attached to the period closest to the invoice date, not the older one
		self::assertSame(self::second(), substr((string)$expense->getFixedCostDue(), 0, 10));
		self::assertCount(1, $this->fixedCosts->missingReceipts(self::USER, $this->companyId));
	}

	public function testADifferentAmountStaysADraftToCheck(): void {
		$this->phone();
		$this->fixedCosts->runDue(null, $this->companyId);
		$result = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), [
			'supplierName' => 'A1 Telekom', 'issueDate' => self::second(), 'total' => '34.90', 'invoiceNumber' => 'A1-1',
		], ['rechnung@a1.net', 'Ihre Rechnung']);
		self::assertNotNull($result);
		self::assertFalse($result['booked']);
		self::assertSame(FixedCostService::STATE_REVIEW, $result['state']);
		self::assertSame(['amount_differs'], $result['reasons']);
		self::assertNotNull($result['expense']->getFileId());
	}

	public function testAVariableAmountIsTakenFromTheReceipt(): void {
		$fc = $this->phone(['variableAmount' => true]);
		$this->fixedCosts->runDue(null, $this->companyId);
		$result = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), [
			'supplierName' => 'A1 Telekom', 'issueDate' => self::second(1), 'total' => '34.12', 'invoiceNumber' => 'A1-2',
		]);
		self::assertTrue($result['booked']);
		self::assertSame(3412, $result['expense']->getGrossTotal());
	}

	/** @return array<string, mixed> result for a receipt that came by itself */
	private function unattended(string $total, string $issued, string $number, bool $unattended = true): array {
		$result = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file('fc-receipt-' . $number . '.pdf'), [
			'supplierName' => 'A1 Telekom', 'issueDate' => $issued, 'total' => $total, 'invoiceNumber' => $number,
		], [], null, $unattended);
		self::assertNotNull($result);
		return $result;
	}

	/** Anyone can send a mail that looks like the supplier's: 29.90 allows up to 44.85. */
	public function testAnUnusualAmountFromTheInboxIsNotBooked(): void {
		$this->phone(['variableAmount' => true]);
		$this->fixedCosts->runDue(null, $this->companyId);
		// The first period has nothing to compare with but the fixed cost itself
		$result = $this->unattended('44.86', self::first(), 'A1-1');
		self::assertFalse($result['booked']);
		self::assertSame(['amount_unusual'], $result['reasons']);
		self::assertSame(4486, $result['expense']->getGrossTotal(), 'the amount is filled in for the person who checks it');
		self::assertTrue($this->unattended('44.85', self::second(), 'A1-2')['booked']);
	}

	public function testForgedReceiptsCannotRaiseTheAmountStepByStep(): void {
		$start = (new DateTimeImmutable(self::first()))->modify('-1 month')->format('Y-m-d');
		$this->phone(['variableAmount' => true, 'startDate' => $start]);
		$this->fixedCosts->runDue(null, $this->companyId);
		self::assertTrue($this->unattended('44.00', $start, 'A1-1')['booked']);
		$second = $this->unattended('65.00', self::first(), 'A1-2');
		self::assertSame(['amount_unusual'], $second['reasons'], 'what was booked by itself is no measure');

		// Booked by a person: from now on usual
		Server::get(ExpenseService::class)->book(self::USER, $this->companyId, (int)$second['expense']->getId());
		self::assertTrue($this->unattended('90.00', self::second(), 'A1-3')['booked']);
	}

	public function testAReversedExpenseIsNoMeasureForTheAmount(): void {
		$this->phone(['variableAmount' => true]);
		$this->fixedCosts->runDue(null, $this->companyId);
		$first = $this->unattended('900.00', self::first(), 'A1-1');
		$expenses = Server::get(ExpenseService::class);
		$expenses->book(self::USER, $this->companyId, (int)$first['expense']->getId());
		$expenses->reverse(self::USER, $this->companyId, (int)$first['expense']->getId());
		self::assertSame(['amount_unusual'], $this->unattended('900.00', self::second(), 'A1-2')['reasons']);
	}

	/** The measure is taken away again before the due day of a receipt that was compared with it. */
	public function testAReversalTakesBackWhatWasComparedWithIt(): void {
		$this->phone(['variableAmount' => true, 'startDate' => self::day('-27 days')]);
		$this->fixedCosts->runDue(null, $this->companyId);
		$expenses = Server::get(ExpenseService::class);
		$first = $this->unattended('300.00', self::day('-27 days'), 'A1-1')['expense'];
		$expenses->book(self::USER, $this->companyId, (int)$first->getId());
		$next = $this->unattended('440.00', self::day('-1 day'), 'A1-2');
		self::assertSame(FixedCostService::STATE_READY, $next['state']);
		$expenses->reverse(self::USER, $this->companyId, (int)$first->getId());
		self::assertSame(0, $this->fixedCosts->runDue(new DateTimeImmutable(self::day('+6 days')), $this->companyId)['booked']);
		self::assertSame(FixedCostService::STATE_REVIEW, $this->expenses->findInCompany($this->companyId, (int)$next['expense']->getId())->getFixedCostState());
	}

	/** What was booked by itself never raises the measure, but a one-off amount does not stay one for ever. */
	public function testUsualAmountsLowerTheMeasureAgain(): void {
		$start = (new DateTimeImmutable(self::first()))->modify('-1 month')->format('Y-m-d');
		$this->phone(['variableAmount' => true, 'startDate' => $start]);
		$this->fixedCosts->runDue(null, $this->companyId);
		$once = $this->unattended('300.00', $start, 'A1-1')['expense'];
		Server::get(ExpenseService::class)->book(self::USER, $this->companyId, (int)$once->getId());
		self::assertTrue($this->unattended('30.50', self::first(), 'A1-2')['booked']);
		self::assertSame(['amount_unusual'], $this->unattended('300.00', self::second(), 'A1-3')['reasons']);
	}

	public function testADraftWhoseReceiptWasRemovedIsComparedAgainAndNotBooked(): void {
		$this->phone(['variableAmount' => true, 'startDate' => self::day('+10 days')]);
		$expenses = Server::get(ExpenseService::class);
		$early = $this->unattended('44.00', self::day('-1 day'), 'A1-1');
		self::assertSame(FixedCostService::STATE_READY, $early['state']);
		$id = (int)$early['expense']->getId();
		$input = ['supplierName' => 'A1', 'receiptDate' => self::day('-1 day'), 'paidOn' => self::day('+10 days'), 'paymentMethod' => 'direct_debit', 'fileId' => null];
		$expenses->update(self::USER, $this->companyId, $id, $input);
		self::assertSame(0, $this->fixedCosts->runDue(new DateTimeImmutable(self::day('+10 days')), $this->companyId)['booked']);

		// The draft still has the amount of the removed receipt: no measure either
		$expenses->update(self::USER, $this->companyId, $id, $input + ['lines' => [['category' => 'telecom', 'amount' => '900.00', 'vatRate' => '20']]]);
		$again = $this->unattended('900.00', self::day('-1 day'), 'A1-2');
		self::assertSame($id, (int)$again['expense']->getId());
		self::assertSame(['amount_unusual'], $again['reasons']);
	}

	/** Without a varying amount: what a person changed in the draft is not written over. */
	public function testAChangedDraftIsNotOverwritten(): void {
		$fc = $this->phone(['startDate' => self::second()]);
		$this->fixedCosts->runDue(null, $this->companyId);
		Server::get(ExpenseService::class)->update(self::USER, $this->companyId, (int)$this->drafts((int)$fc['id'])[0]->getId(), [
			'supplierName' => 'A1', 'paidOn' => self::second(), 'lines' => [['category' => 'telecom', 'amount' => '35.00', 'vatRate' => '20']],
		]);
		self::assertSame(['amount_differs'], $this->unattended('29.90', self::second(), 'A1-1')['reasons']);
	}

	/** Drafts that an older version left waiting for their due day. */
	public function testTheUpdateChecksWaitingDrafts(): void {
		$db = Server::get(IDBConnection::class);
		$states = [];
		foreach (['removed' => [null, 4400], 'unusual' => [77, 90000], 'usual' => [77, 4400]] as $case => [$file, $gross]) {
			$fc = $this->phone(['name' => $case, 'variableAmount' => true, 'startDate' => self::second()]);
			$this->fixedCosts->runDue(null, $this->companyId);
			$draft = $this->drafts((int)$fc['id'])[0];
			$draft->setFileId($file);
			$draft->setSourceFileId(77);
			$draft->setGrossTotal($gross);
			$draft->setFixedCostState(FixedCostService::STATE_READY);
			$this->expenses->update($draft);
			$states[$case] = (int)$draft->getId();
		}
		$old = $this->expenses->findInCompany($this->companyId, $states['usual']);
		$old->setFixedCostId(null);
		$old->setSourceFileId(null);
		$migration = new Version001391Date20261226130000($db);
		$run = fn () => $migration->postSchemaChange($this->createMock(IOutput::class), static fn () => throw new \LogicException(), []);
		$run();
		self::assertSame(
			['removed' => 'missing', 'unusual' => 'review', 'usual' => 'ready'],
			array_map(fn (int $id): ?string => $this->expenses->findInCompany($this->companyId, $id)->getFixedCostState(), $states),
		);
		$this->expenses->update($old);
		$run();
		self::assertSame(77, $this->expenses->findInCompany($this->companyId, $states['usual'])->getSourceFileId(), 'a draft from before the source was stored');
	}

	/** Which way a receipt came decides whether an unusual amount is booked. */
	public function testOnlyReceiptsGivenByAPersonAreBookedWithAnyAmount(): void {
		$xml = '<?xml version="1.0" encoding="UTF-8"?><rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100" xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100" xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100"><rsm:ExchangedDocument><ram:ID>%1$s</ram:ID><ram:TypeCode>380</ram:TypeCode><ram:IssueDateTime><udt:DateTimeString format="102">%2$s</udt:DateTimeString></ram:IssueDateTime></rsm:ExchangedDocument><rsm:SupplyChainTradeTransaction><ram:ApplicableHeaderTradeAgreement><ram:SellerTradeParty><ram:Name>A1 Telekom</ram:Name><ram:SpecifiedTaxRegistration><ram:ID schemeID="VA">ATU62895905</ram:ID></ram:SpecifiedTaxRegistration></ram:SellerTradeParty></ram:ApplicableHeaderTradeAgreement><ram:ApplicableHeaderTradeSettlement><ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode><ram:ApplicableTradeTax><ram:CalculatedAmount>20.00</ram:CalculatedAmount><ram:TypeCode>VAT</ram:TypeCode><ram:BasisAmount>100.00</ram:BasisAmount><ram:CategoryCode>S</ram:CategoryCode><ram:RateApplicablePercent>20</ram:RateApplicablePercent></ram:ApplicableTradeTax><ram:SpecifiedTradeSettlementHeaderMonetarySummation><ram:GrandTotalAmount>120.00</ram:GrandTotalAmount></ram:SpecifiedTradeSettlementHeaderMonetarySummation></ram:ApplicableHeaderTradeSettlement></rsm:SupplyChainTradeTransaction></rsm:CrossIndustryInvoice>';
		$booked = [];
		foreach (['inbox', 'assistant', 'person'] as $i => $way) {
			$fc = $this->phone(['name' => $way, 'variableAmount' => true, 'startDate' => self::second()]);
			$this->fixedCosts->runDue(null, $this->companyId);
			$file = Server::get(IRootFolder::class)->getUserFolder(self::USER)->newFile("fc-receipt-$way.xml", sprintf($xml, "A1-$i", str_replace('-', '', self::second())));
			$imports = Server::get(ExpenseImportService::class);
			$result = $way === 'inbox'
				? $imports->importFile(self::USER, $this->companyId, $file)
				: $imports->importPaths(self::USER, $this->companyId, ['/' . $file->getName()], $way === 'assistant');
			$booked[$way] = $result['created'][0]['booked'] ?? null;
			$this->fixedCosts->delete(self::USER, $this->companyId, (int)$fc['id']);
		}
		self::assertSame(['inbox' => false, 'assistant' => false, 'person' => true], $booked);
	}

	public function testAnUploadByAPersonIsBookedWithAnyAmount(): void {
		$this->phone(['variableAmount' => true]);
		$this->fixedCosts->runDue(null, $this->companyId);
		self::assertTrue($this->unattended('99.00', self::second(), 'A1-1', false)['booked']);
	}

	public function testAnEarlyReceiptIsBookedOnTheDueDay(): void {
		$fc = $this->phone(['startDate' => self::day('+10 days')]);
		$result = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), [
			'supplierVatId' => 'ATU62895905', 'issueDate' => self::day('-1 day'), 'total' => '29.90', 'invoiceNumber' => 'A1-3',
		]);
		self::assertNotNull($result, 'the draft of the coming period is created early');
		self::assertFalse($result['booked']);
		self::assertSame(FixedCostService::STATE_READY, $result['state']);
		self::assertSame(0, $this->fixedCosts->runDue(new DateTimeImmutable(self::day('+5 days')), $this->companyId)['booked']);
		$run = $this->fixedCosts->runDue(new DateTimeImmutable(self::day('+10 days')), $this->companyId);
		self::assertSame(1, $run['booked']);
		self::assertSame(0, $run['created'], 'the period already has its draft');
	}

	public function testOtherReceiptsAreNotTaken(): void {
		$this->phone();
		$this->fixedCosts->runDue(null, $this->companyId);
		self::assertNull($this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), [
			'supplierName' => 'Baumarkt Huber', 'issueDate' => self::day('-3 days'), 'total' => '29.90',
		]));
	}

	public function testABankDebitIsLinkedAndSetsThePaymentDay(): void {
		$fc = $this->phone();
		$this->fixedCosts->runDue(null, $this->companyId);
		$entry = new BankEntry();
		$entry->setCompanyId($this->companyId);
		$entry->setImportId(1);
		$entry->setFingerprint('fc-test-' . bin2hex(random_bytes(6)));
		$entry->setSource('camt');
		$entry->setBookingDate(self::second(2));
		$entry->setAmount(-2990);
		$entry->setCurrency('EUR');
		$entry->setCounterpartyName('A1 Telekom Austria AG');
		$entry->setCounterpartyIban('AT483200000012345864');
		$entry->setStatus(BankEntry::STATUS_OPEN);
		$entry->setCreatedAt(time());
		$entry = Server::get(BankEntryMapper::class)->insert($entry);

		self::assertTrue($this->fixedCosts->matchDebit($entry));
		self::assertSame(BankEntry::STATUS_BOOKED, $entry->getStatus());
		$expense = $this->expenses->findInCompany($this->companyId, (int)$entry->getExpenseId());
		self::assertSame(self::second(), substr((string)$expense->getFixedCostDue(), 0, 10));
		self::assertSame(self::second(2), substr((string)$expense->getPaidOn(), 0, 10));
		self::assertSame('draft', $expense->getStatus(), 'no receipt yet: never booked');

		// The receipt arrives later: booked with the bank's day
		$result = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), [
			'supplierVatId' => 'ATU62895905', 'issueDate' => self::second(-2), 'total' => '29.90', 'invoiceNumber' => 'A1-5',
		]);
		self::assertTrue($result['booked']);
		self::assertSame((int)$expense->getId(), (int)$result['expense']->getId());
		self::assertSame(self::second(2), substr((string)$result['expense']->getPaidOn(), 0, 10));
	}

	/** @return array<string, mixed> */
	private function rent(array $override = []): array {
		return $this->fixedCosts->create(self::USER, $this->companyId, $override + [
			'name' => 'Büro', 'supplierName' => 'Immobilien Huber GmbH', 'receiptVia' => 'contract', 'contractNumber' => 'M-17',
			'contractPath' => 'fc-receipt.pdf', 'frequency' => 'monthly', 'startDate' => self::first(), 'paymentMethod' => 'transfer',
			'lines' => [['category' => 'rent', 'description' => 'Miete {month}', 'amount' => '600', 'vatRate' => '20']],
		]);
	}

	public function testAContractIsTheReceiptOfEveryPeriod(): void {
		try {
			$this->rent(['contractPath' => null, 'variableAmount' => true]);
			self::fail('expected a validation error');
		} catch (ValidationException $e) {
			self::assertSame(['variableAmount', 'contractPath'], array_keys($e->errors));
		}
		$file = $this->file();
		$fc = $this->rent();
		self::assertSame('fc-receipt.pdf', $fc['contractFileName']);
		$content = $file->getContent();
		// The archived copy counts, whatever happens to the user's file
		$file->delete();

		self::assertSame(['created' => 2, 'booked' => 2], $this->fixedCosts->runDue(null, $this->companyId));
		$booked = $this->drafts($fc['id']);
		foreach ([self::first(), self::second()] as $i => $due) {
			self::assertSame('booked', $booked[$i]->getStatus());
			self::assertSame($due, substr((string)$booked[$i]->getReceiptDate(), 0, 10));
			self::assertSame('M-17 ' . substr($due, 5, 2) . '/' . substr($due, 0, 4), $booked[$i]->getReceiptNumber());
			self::assertSame($content, Server::get(ExpenseService::class)->receiptFile(self::USER, $this->companyId, (int)$booked[$i]->getId())->getContent());
		}
		self::assertSame([], $this->fixedCosts->missingReceipts(self::USER, $this->companyId));

		// Saved without choosing the document again, it stays
		$saved = $this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], ['contractPath' => null] + $fc);
		self::assertSame('fc-receipt.pdf', $saved['contractFileName']);

		// Something else from the landlord is no receipt of a period
		self::assertNull($this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), [
			'supplierName' => 'Immobilien Huber GmbH', 'total' => '600.00', 'issueDate' => self::second(), 'invoiceNumber' => 'BK-1', 'warnings' => [], 'lines' => [],
		]));
	}

	public function testAHugeReceiptIsNotBookedByTheJob(): void {
		$this->file();
		$fc = $this->rent();
		$fileId = Server::get(FixedCostMapper::class)->findInCompany($this->companyId, $fc['id'])->getContractFileId();
		$contract = Server::get(IRootFolder::class)->getUserFolder(self::USER)->getFirstNodeById((int)$fileId);
		self::assertInstanceOf(File::class, $contract);
		$contract->putContent(str_repeat('x', InboundInvoiceReader::MAX_BYTES + 1));

		self::assertSame(['created' => 2, 'booked' => 0], $this->fixedCosts->runDue(null, $this->companyId));
		foreach ($this->drafts($fc['id']) as $draft) {
			self::assertSame(['draft', FixedCostService::STATE_REVIEW], [$draft->getStatus(), $draft->getFixedCostState()]);
		}
		// By hand it is still possible
		$id = (int)$this->drafts($fc['id'])[0]->getId();
		Server::get(ExpenseService::class)->book(self::USER, $this->companyId, $id);
		self::assertSame('booked', $this->expenses->findInCompany($this->companyId, $id)->getStatus());
	}

	public function testPortalInfoMailsBecomeReminders(): void {
		$this->fixedCosts->create(self::USER, $this->companyId, [
			'supplierName' => 'Postwerkstatt GmbH', 'matchText' => 'postwerkstatt', 'receiptVia' => 'portal',
			'portalUrl' => 'https://portal.example.org/rechnungen', 'frequency' => 'monthly', 'startDate' => self::day('+3 days'),
			'lines' => [['category' => 'other', 'amount' => '15.00', 'vatRate' => '20']],
		]);
		self::assertTrue($this->fixedCosts->remindFromMail($this->companyId, self::USER, 'service@postwerkstatt.example', 'Neue Rechnung verfügbar', true));
		self::assertFalse($this->fixedCosts->remindFromMail($this->companyId, self::USER, 'news@shop.example', 'Angebote', true));
	}

	public function testContractRemindersRenewTheTerm(): void {
		$lastMonth = self::day('first day of last month');
		$nextMonth = self::day('first day of next month');
		$fc = $this->phone(['contractEnd' => $lastMonth, 'noticeValue' => 1, 'noticeUnit' => 'months', 'renewalMonths' => 1]);
		// Ended without cancellation: extended month by month up to the next first, which may be today
		self::assertSame(LocalClock::date('j') === '1' ? self::day('today') : $nextMonth, $fc['contractEnd']);
		$this->fixedCosts->runDue(null, $this->companyId);
		$stored = Server::get(FixedCostMapper::class)->findInCompany($this->companyId, $fc['id']);
		// The agreed day stays stored: counting on from a shortened 28th would lose the 31st
		self::assertSame($lastMonth, substr((string)$stored->getContractEnd(), 0, 10));
		$this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], $fc);
		$stored = Server::get(FixedCostMapper::class)->findInCompany($this->companyId, $fc['id']);
		self::assertSame($lastMonth, substr((string)$stored->getContractEnd(), 0, 10), 'saving the shown date changes nothing');
		// The last day to cancel (a month before) has passed: no reminder
		self::assertNull($stored->getNoticeReminded());

		$this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], array_merge($fc, ['contractEnd' => self::day('+20 days'), 'noticeValue' => null]));
		$this->fixedCosts->runDue(null, $this->companyId);
		$stored = Server::get(FixedCostMapper::class)->findInCompany($this->companyId, $fc['id']);
		self::assertSame(self::day('+20 days') . ':30', $stored->getNoticeReminded());
	}

	public function testSuggestsRegularPayments(): void {
		$service = Server::get(ExpenseService::class);
		foreach (['-70 days', '-40 days', '-10 days'] as $i => $when) {
			$service->create(self::USER, $this->companyId, [
				'supplierName' => 'Cloudhost GmbH', 'supplierVatId' => 'DE123456789', 'receiptDate' => self::day($when),
				'paidOn' => self::day($when), 'amountsAreGross' => true,
				'lines' => [['category' => 'other', 'amount' => '12.00', 'vatRate' => '19']],
			]);
		}
		$suggestions = $this->fixedCosts->suggestions(self::USER, $this->companyId);
		self::assertCount(1, $suggestions);
		self::assertSame(['Cloudhost GmbH', 'monthly', 1200, 3], [$suggestions[0]['name'], $suggestions[0]['frequency'], $suggestions[0]['amount'], $suggestions[0]['count']]);

		$this->fixedCosts->dismissSuggestion(self::USER, $this->companyId, $suggestions[0]['key']);
		self::assertSame([], $this->fixedCosts->suggestions(self::USER, $this->companyId));
	}

	public function testTheImportPreviewDoesNotArchiveReceipts(): void {
		$this->phone(['startDate' => self::day('+2 days')]);
		// The receipt is there and the debit comes early: the import would book the expense
		$result = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), [
			'supplierVatId' => 'ATU62895905', 'issueDate' => self::day('-1 day'), 'total' => '29.90', 'invoiceNumber' => 'A1-6',
		]);
		self::assertFalse($result['booked']);
		$csv = "Datum;Betrag;Name;IBAN\n" . self::day('-1 day') . ";-29,90;A1 Telekom Austria AG;AT483200000012345864\n";
		$mapping = ['dateFormat' => 'Y-m-d', 'columns' => ['bookingDate' => 'Datum', 'amount' => 'Betrag', 'counterpartyName' => 'Name', 'counterpartyIban' => 'IBAN']];
		$before = $this->files();
		$rows = Server::get(BankImportService::class)->preview(self::USER, $this->companyId, $csv, $mapping)['rows'];
		self::assertTrue($rows[0]['booked']);
		self::assertSame($before, $this->files(), 'a preview leaves no files behind');

		Server::get(BankImportService::class)->import(self::USER, $this->companyId, 'k.csv', $csv, $mapping);
		self::assertCount(count($before) + 1, $this->files(), 'the import books and archives the receipt');
	}

	/** @return list<string> paths of all files the app stored */
	private function files(): array {
		$list = static function (\OCP\Files\Folder $folder) use (&$list): array {
			$out = [];
			foreach ($folder->getDirectoryListing() as $node) {
				array_push($out, ...($node instanceof \OCP\Files\Folder ? $list($node) : [$node->getPath()]));
			}
			return $out;
		};
		$home = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		return $home->nodeExists('Faktura') ? $list($home->get('Faktura')) : [];
	}

	/** @return array<string, array{array<string, mixed>, string}> receipt data, expected reason */
	public static function doubtfulReceipts(): array {
		$out = [];
		foreach (['currency', 'reverse_charge', 'total_mismatch', 'several_rates', 'ambiguous_total', 'duplicate', 'own_invoice'] as $warning) {
			$out[$warning] = [['warnings' => ['guessed', $warning, 'learned']], $warning];
		}
		return $out + [
			'other VAT rate' => [['warnings' => [], 'lines' => [['amount' => '29.90', 'vatRate' => '10']]], 'vat_differs'],
			'no VAT on an e-invoice' => [['warnings' => [], 'lines' => [['amount' => '29.90', 'vatRate' => '0']]], 'vat_differs'],
			'no receipt number' => [['warnings' => ['guessed'], 'invoiceNumber' => null], 'number_unknown'],
		];
	}

	/** @param array<string, mixed> $receipt */
	#[DataProvider('doubtfulReceipts')]
	public function testADoubtfulReceiptIsNeverBookedByItself(array $receipt, string $reason): void {
		$this->phone();
		$this->fixedCosts->runDue(null, $this->companyId);
		$result = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), $receipt + [
			'supplierVatId' => 'ATU62895905', 'invoiceNumber' => 'A1-9', 'issueDate' => self::second(), 'total' => '29.90',
		]);
		self::assertNotNull($result);
		self::assertFalse($result['booked']);
		self::assertSame(FixedCostService::STATE_REVIEW, $result['state']);
		self::assertSame([$reason], $result['reasons']);
	}

	public function testACreditNoteOrASecondCopyDoesNotTakeAPeriod(): void {
		$fc = $this->phone();
		$this->fixedCosts->runDue(null, $this->companyId);
		$receipt = ['supplierVatId' => 'ATU62895905', 'invoiceNumber' => 'A1-9', 'issueDate' => self::second(), 'total' => '29.90', 'warnings' => ['guessed']];
		self::assertNull($this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), ['warnings' => ['credit_note']] + $receipt));
		self::assertNotNull($this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), $receipt));
		$before = $this->fixedCosts->get(self::USER, $this->companyId, $fc['id'])['nextDate'];
		self::assertNull($this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file('fc-receipt-2.pdf'), ['warnings' => ['guessed', 'duplicate']] + $receipt));
		self::assertSame($before, $this->fixedCosts->get(self::USER, $this->companyId, $fc['id'])['nextDate'], 'the coming period is not opened');
	}

	/** @return array<string, mixed> */
	private function receipt(string $number, string $issued): array {
		return ['supplierVatId' => 'ATU62895905', 'invoiceNumber' => $number, 'issueDate' => $issued, 'total' => '29.90', 'warnings' => ['guessed']];
	}

	public function testACorrectedInvoiceIsNotBookedForTheNextPeriod(): void {
		$this->phone(['startDate' => self::day('-8 days')]);
		$this->fixedCosts->runDue(null, $this->companyId);
		self::assertTrue($this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), $this->receipt('A1-9', self::day('-8 days')))['booked']);
		$corrected = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file('fc-receipt-2.pdf'), $this->receipt('A1-9b', self::day('now')));
		self::assertNotNull($corrected);
		self::assertSame([FixedCostService::STATE_REVIEW, ['period_taken']], [$corrected['state'], $corrected['reasons']]);
		self::assertSame('draft', $corrected['expense']->getStatus());
	}

	/** Some suppliers always write the invoice weeks before it is due. */
	public function testInvoicesThatAlwaysComeEarlyNeedNoCheck(): void {
		$this->phone(['startDate' => self::day('-8 days')]);
		$this->fixedCosts->runDue(null, $this->companyId);
		$this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), $this->receipt('A1-9', self::day('-30 days')));
		$early = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file('fc-receipt-2.pdf'), $this->receipt('A1-10', self::day('now')));
		self::assertNotNull($early);
		self::assertSame([], $early['reasons']);
	}

	public function testAPeriodOpenedEarlyIsNotCreatedAgain(): void {
		$start = self::day('-8 days');
		$fc = $this->phone(['startDate' => $start]);
		$this->fixedCosts->runDue(null, $this->companyId);
		$next = substr((string)$this->fixedCosts->get(self::USER, $this->companyId, $fc['id'])['nextDate'], 0, 10);
		$this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), $this->receipt('A1-9', $start));
		$this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file('fc-receipt-2.pdf'), $this->receipt('A1-10', self::day('+15 days')));
		$ended = $this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], ['endDate' => (new DateTimeImmutable($next))->modify('-1 day')->format('Y-m-d')] + $fc);
		self::assertNull($ended['nextDate']);
		$again = $this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], ['endDate' => null] + $fc);
		self::assertGreaterThan($next, substr((string)$again['nextDate'], 0, 10));
	}

	public function testChangingTheRenewalKeepsTheEndThatIsShown(): void {
		$fc = $this->phone(['contractEnd' => self::day('-30 days'), 'renewalMonths' => 12]);
		$shown = (new DateTimeImmutable(self::day('-30 days')))->modify('+12 months')->format('Y-m-d');
		$fc = $this->fixedCosts->get(self::USER, $this->companyId, $fc['id']);
		$end = substr((string)($fc['currentEnd'] ?? $fc['contractEnd']), 0, 10);
		foreach ([12, 1, null] as $renewal) {
			$fc = $this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], array_merge($fc, ['contractEnd' => $end, 'renewalMonths' => $renewal]));
			self::assertSame($end, substr((string)($fc['currentEnd'] ?? $fc['contractEnd']), 0, 10));
		}
		self::assertSame(substr($shown, 0, 7), substr($end, 0, 7));
	}

	public function testAReceiptWithTheTemplatesVatRateIsBooked(): void {
		$this->phone();
		$this->fixedCosts->runDue(null, $this->companyId);
		$result = $this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), [
			'supplierVatId' => 'ATU62895905', 'invoiceNumber' => 'A1-9', 'issueDate' => self::second(), 'total' => '29.90',
			'warnings' => ['guessed', 'learned'], 'lines' => [['amount' => '29.90', 'vatRate' => '20']],
		]);
		self::assertTrue($result['booked']);
	}

	public function testAReceiptOfAnotherPeriodIsNotTaken(): void {
		$fc = $this->phone();
		$this->fixedCosts->runDue(null, $this->companyId);
		$receipt = ['supplierVatId' => 'ATU62895905', 'invoiceNumber' => 'A1-old', 'issueDate' => self::day('-270 days'), 'total' => '29.90'];
		self::assertNull($this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file(), $receipt));
		// Neither does it open the coming period
		$this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], array_merge($fc, ['startDate' => self::day('+10 days')]));
		self::assertNull($this->fixedCosts->attachReceipt(self::USER, $this->companyId, $this->file('fc-receipt-2.pdf'), $receipt));
		self::assertCount(2, $this->drafts($fc['id']));
	}

	/** The first due day of a monthly schedule from today on */
	private static function upcoming(string $start): string {
		return Schedule::next(new DateTimeImmutable($start), 'monthly', new DateTimeImmutable(self::day('-1 day')))->format('Y-m-d');
	}

	public function testAPauseIsNotCaughtUp(): void {
		$fc = $this->phone(['startDate' => self::day('-200 days'), 'active' => false]);
		$fc = $this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], array_merge($fc, ['active' => true]));
		self::assertSame(self::upcoming(self::day('-200 days')), substr((string)$fc['nextDate'], 0, 10));
		self::assertLessThanOrEqual(1, $this->fixedCosts->runDue(null, $this->companyId)['created']);
	}

	public function testANewFrequencyDoesNotRepeatPastPeriods(): void {
		$fc = $this->phone();
		self::assertSame(2, $this->fixedCosts->runDue(null, $this->companyId)['created']);
		$fc = $this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], array_merge($fc, ['frequency' => 'quarterly']));
		self::assertGreaterThanOrEqual(self::day('now'), substr((string)$fc['nextDate'], 0, 10));
		self::assertSame(0, $this->fixedCosts->runDue(null, $this->companyId)['created']);
	}

	public function testALaterEndContinuesAnEndedFixedCost(): void {
		$fc = $this->phone(['endDate' => self::day('-1 day')]);
		$this->fixedCosts->runDue(null, $this->companyId);
		$fc = $this->fixedCosts->get(self::USER, $this->companyId, $fc['id']);
		self::assertNull($fc['nextDate']);
		$fc = $this->fixedCosts->update(self::USER, $this->companyId, $fc['id'], array_merge($fc, ['endDate' => self::day('+90 days')]));
		self::assertSame(self::upcoming(self::first()), substr((string)$fc['nextDate'], 0, 10));
	}

	public function testOneBrokenFixedCostDoesNotStopTheOthers(): void {
		$broken = $this->phone(['startDate' => self::day('-12 days')]);
		$good = $this->phone(['name' => 'Internet']);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_fixed_costs')->set('frequency', $qb->createNamedParameter('daily'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($broken['id'])))->executeStatement();
		self::assertSame(2, $this->fixedCosts->runDue(null, $this->companyId)['created']);
		self::assertCount(2, $this->drafts($good['id']));
		$stored = Server::get(FixedCostMapper::class)->findInCompany($this->companyId, $broken['id']);
		self::assertStringContainsString('could not be created', (string)$stored->getLastError());
		self::assertTrue((bool)$stored->getActive(), 'tried again at the next run');
	}
}
