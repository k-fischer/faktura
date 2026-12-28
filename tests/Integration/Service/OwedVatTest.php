<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\AssetService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ExpenseImportService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\FixedCostService;
use OCA\Faktura\Service\VatPaymentService;
use OCA\Faktura\Service\VatReturnService;
use OCA\Faktura\Tests\Integration\LocalClock;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** VAT the company owes itself as the customer: reverse charge and goods from the EU. */
final class OwedVatTest extends TestCase {
	private const USER = 'faktura-owed-vat-test';

	private int $companyId;
	private string $today;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->today = LocalClock::date('Y-m-d');
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (array_keys(BackupTables::TABLES) as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		foreach (['Faktura', 'rechnung.xml'] as $name) {
			if ($folder->nodeExists($name)) {
				$folder->get($name)->delete();
			}
		}
	}

	private function company(string $country, bool $small = false): void {
		$at = $country === 'AT';
		$this->companyId = (int)Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT', 'countryCode' => $country, 'vatId' => $at ? 'ATU12345678' : 'DE123456789', 'street' => 'Hauptstraße 1',
			'postalCode' => $at ? '1010' : '10115', 'city' => $at ? 'Wien' : 'Berlin', 'smallBusiness' => $small,
		])->getId();
	}

	/**
	 * @param array<string, mixed> $line
	 * @param array<string, mixed> $more
	 */
	private function draft(array $line, array $more = []): int {
		return (int)Server::get(ExpenseService::class)->create(self::USER, $this->companyId, $more + [
			'supplierName' => 'Cloud Ltd', 'supplierVatId' => 'IE6388047V', 'supplierCountry' => 'IE', 'vatCase' => 'service_eu',
			'receiptDate' => $this->today, 'paidOn' => $this->today, 'lines' => [$line + ['category' => 'telecom', 'amount' => '100']],
		])->getId();
	}

	/**
	 * @param array<string, mixed> $line
	 * @param array<string, mixed> $more
	 */
	private function expense(array $line, array $more = [], bool $unpaid = false): Expense {
		return Server::get(ExpenseService::class)->book(self::USER, $this->companyId, $this->draft($line, $more), unpaid: $unpaid);
	}

	/** @return array<string, array{int, int}> basis and tax by field, without the empty ones */
	private function fields(?string $day = null, ?string $period = null): array {
		$day ??= $this->today;
		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($day, 0, 4), $period ?? substr($day, 5, 2));
		$out = [];
		foreach ($r['fields'] as $f) {
			if ($f['base'] !== 0 || $f['tax'] !== 0) {
				$out[$f['key']] = [$f['base'], $f['tax']];
			}
		}
		ksort($out);
		return $out;
	}

	/** @param array<string, array{int, int}> $expected */
	#[DataProvider('cases')]
	public function testVatReturn(string $country, bool $small, string $case, string $rate, array $expected): void {
		$this->company($country, $small);
		$e = $this->expense(['vatRate' => $rate], ['vatCase' => $case]);
		self::assertSame([10000, 0, 10000, 0], [$e->getNetTotal(), $e->getTaxTotal(), $e->getGrossTotal(), $e->getDeductibleTax()], 'the supplier gets what is on the invoice');
		self::assertEquals($expected, $this->fields());
		self::assertEquals($expected, $this->fields(period: 'year'), 'annual return');
		// Reversed on the same day, nothing is left
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$e->getId());
		self::assertSame([], $this->fields());
	}

	public static function cases(): iterable {
		yield 'AT service' => ['AT', false, 'service_eu', '20', ['057' => [0, 2000], '066' => [0, 2000]]];
		yield 'AT service, small business' => ['AT', true, 'service_non_eu', '20', ['057' => [0, 2000], '095' => [0, 2000]]];
		yield 'AT goods' => ['AT', false, 'goods_eu', '10', ['070' => [10000, 0], '073' => [10000, 1000], '065' => [0, 1000]]];
		yield 'AT goods, small business' => ['AT', true, 'goods_eu', '20', ['070' => [10000, 0], '072' => [10000, 2000], '095' => [0, 2000]]];
		yield 'DE service from the EU' => ['DE', false, 'service_eu', '19', [46 => [10000, 1900], 67 => [0, 1900]]];
		yield 'DE service from outside, small business' => ['DE', true, 'service_non_eu', '19', [84 => [10000, 1900], 83 => [0, 1900]]];
		yield 'AT construction' => ['AT', false, 'construction', '20', ['048' => [0, 2000], '082' => [0, 2000]]];
		yield 'AT construction, small business' => ['AT', true, 'construction', '20', ['048' => [0, 2000], '095' => [0, 2000]]];
		yield 'AT scrap' => ['AT', false, 'scrap', '20', ['032' => [0, 2000], '089' => [0, 2000]]];
		yield 'AT mobile phones' => ['AT', false, 'devices', '20', ['057' => [0, 2000], '066' => [0, 2000]]];
		yield 'AT collateral' => ['AT', false, 'collateral', '20', ['044' => [0, 2000], '087' => [0, 2000]]];
		yield 'DE construction' => ['DE', false, 'construction', '19', [84 => [10000, 1900], 67 => [0, 1900]]];
		yield 'DE cleaning, small business' => ['DE', true, 'cleaning', '19', [84 => [10000, 1900], 83 => [0, 1900]]];
		yield 'DE goods' => ['DE', false, 'goods_eu', '7', [93 => [10000, 700], 61 => [0, 700]]];
	}

	public function testPeriodOfTheServiceAlsoWithTaxationOnPayment(): void {
		$this->company('AT');
		$mapper = Server::get(CompanyMapper::class);
		$company = $mapper->find($this->companyId);
		$company->setVatCashBasis(true);
		$mapper->update($company);
		$before = LocalClock::date('Y-m-t', 'first day of last month');
		$e = $this->expense(['vatRate' => '20'], ['serviceOn' => $before, 'paidOn' => null], true);
		self::assertSame([], $this->fields());
		self::assertEquals(['057' => [0, 2000], '066' => [0, 2000]], $this->fields($before), 'owed and deducted although it is not paid');
		// The discount lowers both in the month of the payment; the form takes no negative amounts
		Server::get(ExpenseService::class)->pay(self::USER, $this->companyId, (int)$e->getId(), ['paidOn' => $this->today, 'amount' => '95', 'discount' => true]);
		self::assertEquals(['090' => [0, -100], '067' => [0, -100]], $this->fields());
	}

	/** AT § 19 Abs. 2 Z 1 UStG: within the country an invoice after the month of the service postpones it. */
	public function testDomesticReverseChargeWithALaterInvoice(): void {
		$this->company('AT');
		$before = LocalClock::date('Y-m-t', 'first day of last month');
		$this->expense(['vatRate' => '20', 'category' => 'subcontractors'], ['vatCase' => 'construction', 'supplierCountry' => 'AT', 'supplierVatId' => 'ATU87654321', 'serviceOn' => $before]);
		self::assertSame([], $this->fields($before));
		self::assertEquals(['048' => [0, 2000], '082' => [0, 2000]], $this->fields());
	}

	public function testCasesOfTheOtherCountryAreRefused(): void {
		$this->company('AT');
		$this->draft(['vatRate' => '20'], ['vatCase' => 'scrap']);
		$this->expectException(ValidationException::class);
		$this->draft(['vatRate' => '20'], ['vatCase' => 'metals']);
	}

	public function testUnpaidExpenseReversed(): void {
		$this->company('DE');
		$e = $this->expense(['vatRate' => '19'], ['paidOn' => null, 'serviceOn' => LocalClock::date('Y-m-15', 'first day of last month')], true);
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$e->getId());
		self::assertEquals([46 => [-10000, -1900], 67 => [0, -1900]], $this->fields());
	}

	public function testSmallBusinessHasTheVatAsAnExpenseWhenPaid(): void {
		$this->company('AT', true);
		self::assertFalse((bool)Server::get(CompanyMapper::class)->find($this->companyId)->getShowVatReturn());
		$this->expense(['vatRate' => '20', 'privatePercent' => '25']);
		self::assertTrue((bool)Server::get(CompanyMapper::class)->find($this->companyId)->getShowVatReturn(), 'the VAT return is needed now');
		$summary = fn (): array => Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)substr($this->today, 0, 4));
		self::assertSame(-7500, $summary()['profit']);
		$this->payVat('20');
		$s = $summary();
		self::assertSame([1500, 500], [$s['vatPayments']['paid'], $s['vatPayments']['notExpense']], 'without the private share');
		self::assertSame(-9000, $s['profit']);
		self::assertSame($s['profit'], -array_sum(array_column($s['entries'], 'amount')));
	}

	public function testVatOnAnAssetCountsOnlyWithItsCost(): void {
		$this->company('AT', true);
		$e = $this->expense(['vatRate' => '20', 'amount' => '3000', 'category' => 'depreciation', 'description' => 'Server'], ['vatCase' => 'goods_eu']);
		$assets = Server::get(AssetService::class);
		$candidate = $assets->candidates(self::USER, $this->companyId)[0];
		self::assertSame([300000, 360000], [$candidate['net'], $candidate['cost']]);
		$assets->create(self::USER, $this->companyId, ['name' => 'Server', 'acquiredOn' => $this->today, 'cost' => '3600',
			'method' => 'linear', 'usefulLifeYears' => 3, 'expenseLineId' => $candidate['expenseLineId']]);
		$this->payVat('600');
		$s = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)substr($this->today, 0, 4));
		self::assertSame([0, 60000], [$s['vatPayments']['paid'], $s['vatPayments']['notExpense']], (string)$e->getNumber());
		self::assertSame(-$s['expenseTotal'], $s['profit']);
	}

	/** Net method in Austria: payments to the tax office do not count, so the VAT counts with the expense. */
	public function testVatThatIsNotDeductibleIsAnExpense(): void {
		$this->company('AT');
		$this->expense(['vatRate' => '20', 'deductible' => false]);
		$this->expense(['vatRate' => '20']);
		$s = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)substr($this->today, 0, 4));
		self::assertSame(-22000, $s['profit']);
	}

	private function payVat(string $amount): void {
		Server::get(VatPaymentService::class)->create(self::USER, $this->companyId, [
			'paidOn' => $this->today, 'amount' => $amount, 'vatYear' => (int)substr($this->today, 0, 4), 'period' => substr($this->today, 5, 2),
		]);
	}

	public function testExport(): void {
		$this->company('DE');
		$export = Server::get(AccountingExportService::class);
		$export->updateSettings(self::USER, $this->companyId, ['chart' => 'SKR03', 'consultantNumber' => '1234567', 'clientNumber' => '815', 'accountLength' => '4', 'fiscalYearStartMonth' => '1']);
		$this->expense(['vatRate' => '19', 'privatePercent' => '20']);
		$file = $export->export(self::USER, $this->companyId, 'datev', (int)substr($this->today, 0, 4), substr($this->today, 5, 2));
		$rows = array_map(static function (string $l): array {
			$r = str_getcsv($l, ';', '"', '');
			return [$r[0], $r[6], $r[7], $r[8]];
		}, array_slice(explode("\r\n", rtrim($file['content'])), 2));
		self::assertSame([['80,00', '4920', '1200', '506'], ['20,00', '1800', '1200', '6506']], $rows);
		$warnings = $export->preview(self::USER, $this->companyId, 'datev', (int)substr($this->today, 0, 4), substr($this->today, 5, 2))['warnings'];
		self::assertSame([], array_values(array_filter($warnings, static fn (array $w): bool => in_array($w['code'], ['reverse_charge', 'no_tax_key'], true))));
	}

	public function testExpensesToCheckAreNamed(): void {
		$this->company('AT', true);
		$missing = $this->expense(['vatRate' => '0'], ['vatCase' => null]);
		$this->expense(['vatRate' => '20']);
		$this->expense(['vatRate' => '0'], ['vatCase' => null, 'supplierCountry' => 'AT', 'supplierVatId' => null]);
		$reversed = $this->expense(['vatRate' => '0'], ['vatCase' => null]);
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$reversed->getId());
		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($this->today, 0, 4), substr($this->today, 5, 2));
		self::assertSame([(int)$missing->getId()], array_column($r['unclearExpenses'], 'id'));
		self::assertSame([[10000, 2000, 0]], array_map(static fn (array $o): array => [$o['base'], $o['tax'], $o['inputTax']], $r['owed']));
	}

	public function testDraftKeepsTheCaseAndRefusesForeignRates(): void {
		$this->company('AT');
		$expenses = Server::get(ExpenseService::class);
		$id = $this->draft(['vatRate' => '20'], ['serviceOn' => $this->today]);
		$e = $expenses->update(self::USER, $this->companyId, $id, ['supplierName' => 'Cloud Ltd', 'receiptDate' => $this->today]);
		self::assertSame(['service_eu', 2000, 2000], [$e->getVatCase(), $e->getOwedTax(), $e->getOwedDeductible()], 'a client that does not know the field');
		self::assertSame($this->today, substr((string)$expenses->get(self::USER, $this->companyId, $id)['expense']->getServiceOn(), 0, 10));
		$e = $expenses->update(self::USER, $this->companyId, $id, ['supplierName' => 'Cloud Ltd', 'vatCase' => null]);
		self::assertSame([null, null, 0], [$e->getVatCase(), $e->getServiceOn(), $e->getOwedTax()]);
		$this->expectException(ValidationException::class);
		$this->draft(['vatRate' => '23']);
	}

	public function testEInvoiceAndNextOneOfTheSupplier(): void {
		$this->company('AT');
		$xml = file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/reverse-charge-ubl.xml');
		$file = Server::get(IRootFolder::class)->getUserFolder(self::USER)->newFile('rechnung.xml', $xml);
		$result = Server::get(ExpenseImportService::class)->importPaths(self::USER, $this->companyId, ['/rechnung.xml']);
		self::assertCount(1, $result['created'], json_encode($result, JSON_THROW_ON_ERROR));
		$e = Server::get(ExpenseService::class)->get(self::USER, $this->companyId, (int)$result['created'][0]['id'])['expense'];
		self::assertSame(['service_eu', 10000, 2000, 2000], [$e->getVatCase(), $e->getGrossTotal(), $e->getOwedTax(), $e->getOwedDeductible()]);
		self::assertNotNull($file);
	}

	public function testFixedCost(): void {
		$this->company('AT', true);
		$fixed = Server::get(FixedCostService::class);
		$fc = $fixed->create(self::USER, $this->companyId, [
			'supplierName' => 'Cloud Ltd', 'supplierCountry' => 'IE', 'receiptVia' => 'portal', 'frequency' => 'monthly', 'startDate' => $this->today,
			'vatCase' => 'service_eu', 'lines' => [['category' => 'telecom', 'amount' => '100', 'vatRate' => '20']],
		]);
		self::assertSame(['service_eu', 10000], [$fc['vatCase'], $fc['grossTotal']]);
		$fixed->runDue(companyId: $this->companyId);
		$drafts = Server::get(ExpenseService::class)->search(self::USER, $this->companyId, 'draft');
		self::assertSame([['service_eu', 10000, 2000, 0]], array_map(static fn (Expense $e): array => [$e->getVatCase(), $e->getGrossTotal(), $e->getOwedTax(), $e->getOwedDeductible()], $drafts));
	}
}
