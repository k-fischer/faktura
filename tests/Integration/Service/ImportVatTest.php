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
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\VatReturnService;
use OCA\Faktura\Tests\Integration\LocalClock;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Import VAT on the receipt of the customs office or the forwarder. */
final class ImportVatTest extends TestCase {
	private const USER = 'faktura-import-vat-test';

	private int $companyId;
	private string $today;
	private string $before;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->today = LocalClock::date('Y-m-d');
		$this->before = LocalClock::date('Y-m-15', 'first day of last month');
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (array_keys(BackupTables::TABLES) as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
	}

	private function company(string $country, bool $small = false, bool $cashBasis = false): void {
		$at = $country === 'AT';
		$this->companyId = (int)Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster Handel', 'countryCode' => $country, 'vatId' => $at ? 'ATU12345678' : 'DE123456789', 'street' => 'Hauptstraße 1',
			'postalCode' => $at ? '1010' : '10115', 'city' => $at ? 'Wien' : 'Berlin', 'smallBusiness' => $small,
		])->getId();
		if ($cashBasis) {
			$mapper = Server::get(CompanyMapper::class);
			$company = $mapper->find($this->companyId);
			$company->setVatCashBasis(true);
			$mapper->update($company);
		}
	}

	/**
	 * Invoice of a forwarder: EUR 40 duty, EUR 200 import VAT and a fee of EUR 60 with VAT.
	 *
	 * @param array<string, mixed> $more
	 */
	private function draft(array $more = [], string $kind = 'customs', string $rate = '20', string $private = '0'): int {
		return (int)Server::get(ExpenseService::class)->create(self::USER, $this->companyId, $more + [
			'supplierName' => 'Spedition', 'receiptDate' => $this->today, 'paidOn' => $this->today, 'amountsAreGross' => false,
			'lines' => [
				['category' => 'goods', 'description' => 'Zoll', 'amount' => '40', 'vatRate' => '0'],
				['category' => 'goods', 'description' => 'EUSt', 'amount' => '200', 'importVat' => $kind, 'privatePercent' => $private],
				['category' => 'fees', 'description' => 'Verzollung', 'amount' => '60', 'vatRate' => $rate],
			],
		])->getId();
	}

	private function book(int $id, bool $unpaid = false): Expense {
		return Server::get(ExpenseService::class)->book(self::USER, $this->companyId, $id, unpaid: $unpaid);
	}

	/** @return array<string, int> tax by field, without the empty ones and the amount payable */
	private function fields(?string $day = null, ?string $period = null): array {
		$day ??= $this->today;
		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($day, 0, 4), $period ?? substr($day, 5, 2));
		$out = [];
		foreach ($r['fields'] as $f) {
			self::assertSame(0, $f['base']);
			if ($f['key'] === $r['payableField']) {
				self::assertSame(-$r['inputTax'], $f['tax']);
			} elseif ($f['tax'] !== 0) {
				$out[$f['key']] = $f['tax'];
			}
		}
		ksort($out);
		return $out;
	}

	/** @param array<string, int> $expected */
	#[DataProvider('kinds')]
	public function testVatReturn(string $country, string $kind, string $rate, array $expected): void {
		$this->company($country);
		$e = $this->book($this->draft(kind: $kind, rate: $rate));
		self::assertSame([10000, 20000 + 60 * (int)$rate, 30000 + 60 * (int)$rate], [$e->getNetTotal(), $e->getTaxTotal(), $e->getGrossTotal()]);
		self::assertSame($this->today, substr((string)$e->getServiceOn(), 0, 10), 'without another day the receipt date');
		self::assertEquals($expected, $this->fields());
		self::assertEquals($expected, $this->fields(period: 'year'), 'annual return');
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$e->getId());
		self::assertSame([], $this->fields());
	}

	public static function kinds(): iterable {
		yield 'AT paid to customs' => ['AT', 'customs', '20', ['060' => 1200, '061' => 20000]];
		yield 'AT tax account' => ['AT', 'account', '20', ['060' => 1200, '083' => 20000]];
		yield 'DE' => ['DE', 'customs', '19', [66 => 1140, 62 => 20000]];
	}

	public function testDayOfTheImportCountsAlsoWithoutPayment(): void {
		$this->company('AT', cashBasis: true);
		$e = $this->book($this->draft(['serviceOn' => $this->before, 'paidOn' => null]), true);
		self::assertEquals(['061' => 20000], $this->fields($this->before));
		self::assertSame([], $this->fields(), 'the fee is not paid yet');
		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($this->today, 0, 4), substr($this->today, 5, 2));
		self::assertSame([1200], array_column($r['unpaidExpenses'], 'tax'));
		$expenses = Server::get(ExpenseService::class);
		$expenses->pay(self::USER, $this->companyId, (int)$e->getId(), ['paidOn' => $this->today, 'amount' => '156']);
		self::assertEquals(['060' => 600], $this->fields(), 'half of it is paid');
		$expenses->pay(self::USER, $this->companyId, (int)$e->getId(), ['paidOn' => $this->today]);
		self::assertEquals(['060' => 1200], $this->fields());
		self::assertEquals(['061' => 20000], $this->fields($this->before));
		$expenses->reverse(self::USER, $this->companyId, (int)$e->getId());
		self::assertEquals(['067' => -20000], $this->fields(), 'taken back in a later month');
	}

	public function testDiscountDoesNotLowerIt(): void {
		$this->company('DE');
		$e = $this->book($this->draft(['paidOn' => null], rate: '19'), true);
		$expenses = Server::get(ExpenseService::class);
		// EUR 311.40 less 10 % of duty and fee
		$expenses->pay(self::USER, $this->companyId, (int)$e->getId(), ['paidOn' => $this->today, 'amount' => '300.26', 'discount' => true]);
		self::assertEquals([66 => 1140 - 114, 62 => 20000], $this->fields());
		$unpaid = $this->book($this->draft(['paidOn' => null], rate: '19'), true);
		$this->expectException(ValidationException::class);
		$expenses->pay(self::USER, $this->companyId, (int)$unpaid->getId(), ['paidOn' => $this->today, 'amount' => '150', 'discount' => true]);
	}

	public function testDraft(): void {
		$this->company('AT');
		$expenses = Server::get(ExpenseService::class);
		$id = $this->draft(['serviceOn' => $this->before]);
		$e = $expenses->update(self::USER, $this->companyId, $id, ['supplierName' => 'Spedition', 'receiptDate' => $this->today]);
		self::assertSame([$this->before, 21200], [substr((string)$e->getServiceOn(), 0, 10), $e->getDeductibleTax()], 'a client that does not know the field');
		self::assertSame([null, 'customs', null], array_map(static fn ($l): ?string => $l->getImportVat(), $expenses->get(self::USER, $this->companyId, $id)['lines']));
		$e = $expenses->update(self::USER, $this->companyId, $id, ['supplierName' => 'Spedition', 'lines' => [['category' => 'goods', 'amount' => '40', 'vatRate' => '0']]]);
		self::assertNull($e->getServiceOn());
		$this->expectException(ValidationException::class);
		$this->draft(['vatCase' => 'service_non_eu']);
	}

	public function testAccountAtTheTaxOfficeIsAustrian(): void {
		$this->company('DE');
		$this->expectException(ValidationException::class);
		$this->draft(kind: 'account');
	}

	public function testSmallBusinessHasItInTheCost(): void {
		$this->company('AT', true);
		$this->book($this->draft());
		self::assertSame([], $this->fields());
		self::assertSame(-31200, Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)substr($this->today, 0, 4))['profit']);
	}

	public function testAssets(): void {
		$line = [['category' => 'depreciation', 'description' => 'EUSt Maschine', 'amount' => '600', 'importVat' => 'customs']];
		$this->company('DE');
		$this->book($this->draft(['lines' => $line]));
		self::assertSame([], Server::get(AssetService::class)->candidates(self::USER, $this->companyId), 'deducted, so no cost');
		$this->tearDown();
		$this->company('DE', true);
		$this->book($this->draft(['lines' => $line]));
		self::assertSame([60000], array_column(Server::get(AssetService::class)->candidates(self::USER, $this->companyId), 'cost'));
	}

	public function testDatev(): void {
		$this->company('DE');
		$export = Server::get(AccountingExportService::class);
		$export->updateSettings(self::USER, $this->companyId, ['chart' => 'SKR04', 'consultantNumber' => '1234567', 'clientNumber' => '815', 'accountLength' => '4', 'fiscalYearStartMonth' => '1']);
		$this->book($this->draft(rate: '19', private: '25'));
		$file = $export->export(self::USER, $this->companyId, 'datev', (int)substr($this->today, 0, 4), substr($this->today, 5, 2));
		$rows = array_map(static function (string $l): array {
			$r = str_getcsv($l, ';', '"', '');
			return [$r[0], $r[6], $r[7], $r[8]];
		}, array_slice(explode("\r\n", rtrim($file['content'])), 2));
		self::assertEqualsCanonicalizing([['40,00', '5200', '1800', ''], ['71,40', '6420', '1800', '9'], ['150,00', '1433', '1800', ''], ['50,00', '2100', '1800', '']], $rows);
	}

	/** The import a month before: booked there against the creditors, the payment clears both. */
	public function testRzlOnTheDayOfTheImport(): void {
		$this->company('AT');
		$e = $this->book($this->draft(['paidOn' => null, 'serviceOn' => $this->before], 'account'), true);
		Server::get(ExpenseService::class)->pay(self::USER, $this->companyId, (int)$e->getId(), ['paidOn' => $this->today]);
		$rows = function (string $day): array {
			$file = Server::get(AccountingExportService::class)->export(self::USER, $this->companyId, 'rzl', (int)substr($day, 0, 4), substr($day, 5, 2));
			return array_map(static function (string $l): array {
				$r = explode(';', $l);
				return [$r[0], $r[6], $r[7], $r[8], $r[16], $r[17], $r[18]];
			}, explode("\r\n", rtrim($file['content'])));
		};
		self::assertSame([['2512', '200,00', '0,00', '0,00', '98', '4', '23'], ['33000', '0,00', '200,00', '0,00', '98', '4', '23']], $rows($this->before));
		self::assertContains(['33000', '312,00', '0,00', '0,00', '', '', '99'], $rows($this->today));
	}

	public function testRzlPaidToTheCustomsOffice(): void {
		$this->company('AT');
		$this->book($this->draft());
		$file = Server::get(AccountingExportService::class)->export(self::USER, $this->companyId, 'rzl', (int)substr($this->today, 0, 4), substr($this->today, 5, 2));
		$rows = array_map(static fn (string $l): array => explode(';', $l), explode("\r\n", rtrim($file['content'])));
		$rows = array_values(array_filter($rows, static fn (array $r): bool => $r[0] === '2510'));
		self::assertCount(1, $rows);
		self::assertSame(['200,00', '98', '4'], [$rows[0][6], $rows[0][16], $rows[0][17]]);
		self::assertNotSame('23', $rows[0][18]);
	}
}
