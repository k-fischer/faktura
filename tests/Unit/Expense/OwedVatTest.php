<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

use OCA\Faktura\Country\At\AtCountryModule;
use OCA\Faktura\Country\De\DeCountryModule;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpensePart;
use OCA\Faktura\Expense\OwedVat;
use OCA\Faktura\Service\ExpenseParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OwedVatTest extends TestCase {
	public function testAmounts(): void {
		self::assertSame([2000, 2000], OwedVat::of(10000, 20_000_000, true, 0, false));
		self::assertSame([2000, 1600], OwedVat::of(10000, 20_000_000, true, 20_000_000, false), 'private share');
		self::assertSame([2000, 0], OwedVat::of(10000, 20_000_000, true, 0, true), 'small business');
		self::assertSame([2000, 0], OwedVat::of(10000, 20_000_000, false, 0, false));
		self::assertSame([-190, -190], OwedVat::of(-1000, 19_000_000, true, 0, false));
	}

	/** @param array{string, ?string, ?string, string} $invoice category, country, VAT ID, country of the company */
	#[DataProvider('invoices')]
	public function testCaseOfAnEInvoice(array $invoice, ?string $case): void {
		self::assertSame($case, OwedVat::suggest(...$invoice));
	}

	public static function invoices(): iterable {
		yield 'service from the EU' => [['AE', 'IE', 'IE6388047V', 'AT'], OwedVat::SERVICE_EU];
		yield 'only the VAT ID' => [['AE', null, 'EL 123456789', 'DE'], OwedVat::SERVICE_EU];
		yield 'service from outside' => [['AE', 'US', null, 'DE'], OwedVat::SERVICE_NON_EU];
		yield 'OSS number of a supplier outside the EU' => [['AE', null, 'EU372000041', 'AT'], OwedVat::SERVICE_NON_EU];
		yield 'goods from the EU' => [['K', 'DE', 'DE123456789', 'AT'], OwedVat::GOODS_EU];
		yield 'goods from outside the EU' => [['K', 'CH', null, 'AT'], null];
		yield 'domestic reverse charge' => [['AE', 'AT', 'ATU12345678', 'AT'], OwedVat::CONSTRUCTION];
		yield 'domestic, only the VAT ID' => [['AE', null, 'DE123456789', 'DE'], OwedVat::CONSTRUCTION];
		yield 'goods from the EU, supplier in the country' => [['K', 'AT', 'ATU12345678', 'AT'], null];
		yield 'foreign address, domestic VAT ID' => [['AE', 'DE', 'ATU12345678', 'AT'], null];
		yield 'unknown' => [['AE', null, null, 'AT'], null];
	}

	/** @param array{string, string, ?string, ?string} $dates case, receipt, service, payment */
	#[DataProvider('days')]
	public function testDay(string $country, array $dates, string $day): void {
		$module = $country === 'AT' ? new AtCountryModule() : new DeCountryModule();
		self::assertSame($day, $module->getOwedVatDay(...$dates));
	}

	public static function days(): iterable {
		foreach (['AT', 'DE'] as $c) {
			yield $c . ' EU service: receipt date if nothing else is known' => [$c, [OwedVat::SERVICE_EU, '2026-04-10', null, '2026-05-02'], '2026-04-10'];
			yield $c . ' EU service: a later invoice postpones nothing' => [$c, [OwedVat::SERVICE_EU, '2026-04-10', '2026-03-31', null], '2026-03-31'];
			yield $c . ' EU service: paid before' => [$c, [OwedVat::SERVICE_EU, '2026-01-10', '2026-03-31', '2026-01-15'], '2026-01-15'];
			yield $c . ' goods: down payments do not count' => [$c, [OwedVat::GOODS_EU, '2026-03-05', '2026-03-04', '2026-02-01'], '2026-03-05'];
			yield $c . ' goods: not before they arrive' => [$c, [OwedVat::GOODS_EU, '2026-02-25', '2026-03-04', null], '2026-03-04'];
		}
		yield 'AT service from outside: as within the EU' => ['AT', [OwedVat::SERVICE_NON_EU, '2026-04-10', '2026-03-31', null], '2026-03-31'];
		yield 'DE service from outside: with the invoice' => ['DE', [OwedVat::SERVICE_NON_EU, '2026-04-10', '2026-03-31', null], '2026-04-10'];
		yield 'DE service from outside: at the latest in the month after' => ['DE', [OwedVat::SERVICE_NON_EU, '2026-06-10', '2026-01-31', null], '2026-02-28'];
		yield 'DE service from outside: paid before' => ['DE', [OwedVat::SERVICE_NON_EU, '2026-04-10', '2026-03-31', '2026-03-01'], '2026-03-01'];
		yield 'AT domestic: invoice in the month of the service' => ['AT', [OwedVat::CONSTRUCTION, '2026-03-31', '2026-03-10', null], '2026-03-10'];
		yield 'AT domestic: a later invoice postpones it' => ['AT', [OwedVat::CONSTRUCTION, '2026-04-10', '2026-03-31', '2026-04-20'], '2026-04-10'];
		yield 'AT domestic: by one month at the most' => ['AT', [OwedVat::SCRAP, '2026-06-10', '2026-01-31', null], '2026-02-28'];
		yield 'AT domestic: paid after the service, before the invoice' => ['AT', [OwedVat::CONSTRUCTION, '2026-04-10', '2026-03-10', '2026-03-20'], '2026-04-10'];
		yield 'AT domestic: paid before the service' => ['AT', [OwedVat::CONSTRUCTION, '2026-04-10', '2026-03-10', '2026-02-20'], '2026-02-20'];
		yield 'AT domestic: service not known' => ['AT', [OwedVat::DEVICES, '2026-04-10', null, '2026-04-20'], '2026-04-10'];
		yield 'DE domestic: with the invoice' => ['DE', [OwedVat::CONSTRUCTION, '2026-04-10', '2026-03-31', null], '2026-04-10'];
		yield 'DE domestic: at the latest in the month after' => ['DE', [OwedVat::CLEANING, '2026-06-10', '2026-01-31', null], '2026-02-28'];
		yield 'AT goods: late invoice' => ['AT', [OwedVat::GOODS_EU, '2026-05-10', '2026-01-31', null], '2026-02-15'];
		yield 'DE goods: late invoice' => ['DE', [OwedVat::GOODS_EU, '2026-05-10', '2026-01-31', null], '2026-02-28'];
	}

	public function testFieldsExistInBothForms(): void {
		foreach ([[new AtCountryModule(), ['20', '13', '10', '4.9', '19']], [new DeCountryModule(), ['19', '7']]] as [$country, $rates]) {
			foreach ([$country->getVatReturnForm(), $country->getVatAnnualForm(2026)] as $form) {
				foreach (array_keys($form['owedInputFields']) as $case) {
					self::assertContains($case, OwedVat::CASES);
					self::assertArrayHasKey($form['owedInputFields'][$case], $form['fields']);
					foreach ($rates as $rate) {
						self::assertArrayHasKey((string)$country->getOwedVatField($case, (int)round((float)$rate * 1_000_000)), $form['fields']);
					}
				}
			}
			self::assertNull($country->getOwedVatField(OwedVat::SERVICE_EU, 21_000_000));
		}
		self::assertNull((new AtCountryModule())->getOwedVatField(OwedVat::METALS, 20_000_000), 'part of scrap in Austria');
	}

	public function testPartPaymentsShareTheVatOwed(): void {
		$line = new ExpenseLine();
		$line->setNet(10000);
		$line->setVatRateE6(20_000_000);
		$line->setOwedTax(2000);
		$line->setOwedDeductible(1600);
		$expense = new Expense();
		$expense->setVatCase(OwedVat::SERVICE_EU);
		$expense->setGrossTotal(10000);
		OwedVat::setTotals($expense, [$line]);
		$part = new ExpensePart();
		$part->setAmount(3333);
		$shares = ExpenseParts::splitOne($expense, [$line], [$part], false);
		self::assertSame([[667, 533], [1333, 1067]], array_map(static fn (Expense $e): array => [$e->getOwedTax(), $e->getOwedDeductible()], $shares));
	}
}
