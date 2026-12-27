<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\AuditLogEntry;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\Service\AuditAnchorService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\DirectDebitTerms;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Service\OpenDrafts;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Half past midnight on New Year's Day: in UTC it is still the old year. */
class DayAroundMidnightTest extends TestCase {
	private int $now;
	private ITimeFactory $time;

	protected function setUp(): void {
		$this->now = (int)strtotime('2026-12-31T23:30:00Z');
		$this->time = $this->createMock(ITimeFactory::class);
		$this->time->method('getTime')->willReturn($this->now);
	}

	public function testPreviewOfADraftWithoutADate(): void {
		$lines = $this->createMock(DocumentLineMapper::class);
		$lines->method('findByDocument')->willReturn([]);
		$factory = new InvoiceDataFactory($this->createMock(DocumentMapper::class), $lines, $this->createMock(DocumentTaxMapper::class),
			Server::get(CountryRegistry::class), Server::get(DirectDebitTerms::class), $this->time);
		$company = new Company();
		$company->setCountryCode('AT');
		$company->setName('Muster IT e.U.');
		$company->setCurrency('EUR');
		$company->setQuoteValidDays(30);
		$draft = static function (string $type): Document {
			$d = new Document();
			$d->setId(1);
			$d->setCompanyId(1);
			$d->setType($type);
			$d->setStatus('draft');
			$d->setCurrency('EUR');
			return $d;
		};
		$data = $factory->fromDraft($draft('quote'), $company, null, 'ENTWURF');
		self::assertSame(['2027-01-01', '2027-01-31'], [$data->issueDate->format('Y-m-d'), $data->validUntil?->format('Y-m-d')]);
		$data = $factory->fromDraft($draft('invoice'), $company, null, 'ENTWURF');
		self::assertGreaterThanOrEqual('2027-01-01', $data->dueDate?->format('Y-m-d'));
		self::assertSame('2027-01-01', $data->issueDate->format('Y-m-d'));
	}

	public function testExpenseDraftWithoutAnyDateCountsInTheNewYear(): void {
		$expense = new Expense();
		$expense->setGrossTotal(1200);
		$expense->setCreatedAt($this->now);
		$expenses = $this->createMock(ExpenseMapper::class);
		$expenses->method('findDrafts')->willReturn([$expense]);
		$drafts = new OpenDrafts($expenses);
		self::assertSame(0, $drafts->between(1, '2026-01-01', '2027-01-01', false)['count']);
		self::assertSame(1, $drafts->between(1, '2027-01-01', '2028-01-01', false)['count']);
	}

	public function testAuditAnchorIsFiledInTheNewYear(): void {
		$entry = new AuditLogEntry();
		$entry->setId(7);
		$entry->setHash('abc');
		$entry->setCreatedAt($this->now);
		$entries = $this->createMock(AuditLogEntryMapper::class);
		$entries->method('findLatest')->willReturn($entry);
		$company = new Company();
		$company->setName('Muster IT e.U.');
		$companies = $this->createMock(CompanyMapper::class);
		$companies->method('find')->willReturn($company);
		$export = $this->createMock(DocumentExportService::class);
		$export->expects(self::once())->method('storeNew')
			->with(1, self::anything(), '2027', 'audit-2027-01-01-7.json', self::stringContains('2027-01-01T00:30:00+01:00'))
			->willReturn($this->createMock(File::class));
		(new AuditAnchorService($entries, $companies, $export, $this->createMock(AuditLogService::class), $this->time))->anchor(1);
	}

	public function testTheMomentIsKeptInLocalTime(): void {
		self::assertSame('2027-01-01 00:30:00', LocalDate::now($this->time)->format('Y-m-d H:i:s'));
		self::assertSame($this->now, LocalDate::now($this->time)->getTimestamp());
	}
}
