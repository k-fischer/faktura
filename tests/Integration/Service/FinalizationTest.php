<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\DocumentFinalizer;
use OCA\Faktura\Service\NumberRangeService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class FinalizationTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents',
		'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log'];

	private DocumentFinalizer $finalizer;
	private DocumentMapper $documents;
	private DocumentLineMapper $lines;
	private AuditLogService $audit;
	private IDBConnection $db;
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$this->finalizer = Server::get(DocumentFinalizer::class);
		$this->documents = Server::get(DocumentMapper::class);
		$this->lines = Server::get(DocumentLineMapper::class);
		$this->audit = Server::get(AuditLogService::class);
		$this->db = Server::get(IDBConnection::class);
	}

	protected function tearDown(): void {
		foreach ($this->companyIds as $id) {
			foreach (self::TABLES as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
	}

	/** @return array{0: Company, 1: Customer} */
	private function companyWithCustomer(bool $smallBusiness = false): array {
		$c = new Company();
		$c->setName('Muster IT e.U.');
		$c->setCountryCode('AT');
		$c->setCurrency('EUR');
		$c->setVatId('ATU12345678');
		$c->setSmallBusiness($smallBusiness);
		$c->setCreatedAt(time());
		$c->setUpdatedAt(time());
		$c = Server::get(CompanyMapper::class)->insert($c);
		$this->companyIds[] = $c->getId();

		$cu = new Customer();
		$cu->setCompanyId($c->getId());
		$cu->setCustomerNumber('K-1');
		$cu->setKind('business');
		$cu->setName('Beispiel GmbH');
		$cu->setCountryCode('AT');
		$cu->setCreatedAt(time());
		$cu->setUpdatedAt(time());
		return [$c, Server::get(CustomerMapper::class)->insert($cu)];
	}

	/**
	 * @param list<array{string, string, string, string}> $lines [quantity, unit price, category, rate]
	 */
	private function draft(Company $company, ?Customer $customer, array $lines, string $issueDate = '2026-12-09', string $type = 'invoice', ?int $ref = null): Document {
		$d = new Document();
		$d->setCompanyId($company->getId());
		$d->setType($type);
		$d->setStatus('draft');
		$d->setCustomerId($customer?->getId());
		$d->setReferencedDocumentId($ref);
		$d->setIssueDate($issueDate);
		$d->setCurrency('EUR');
		$d->setCountryCode('AT');
		$d->setLanguage('de');
		$d->setSmallBusiness($company->getSmallBusiness());
		$d->setCreatedAt(time());
		$d->setUpdatedAt(time());
		$d = $this->documents->insert($d);
		foreach ($lines as $i => [$qty, $price, $category, $rate]) {
			$l = new DocumentLine();
			$l->setCompanyId($company->getId());
			$l->setDocumentId($d->getId());
			$l->setPosition($i + 1);
			$l->setName('Position ' . ($i + 1));
			$l->setQuantityE6(ScaledDecimal::toInt($qty));
			$l->setUnitCode('H87');
			$l->setUnitPriceE6(ScaledDecimal::toInt($price));
			$l->setVatCategory($category);
			$l->setVatRateE6(ScaledDecimal::toInt($rate));
			$this->lines->insert($l);
		}
		return $d;
	}

	private function assertFinalizationFails(string $reason, Company $company, Document $doc): void {
		try {
			$this->finalizer->finalize($company->getId(), $doc->getId(), 'test');
			self::fail('Finalization should have failed with reason ' . $reason);
		} catch (FinalizationException $e) {
			self::assertSame($reason, $e->reason);
		}
	}

	public function testFinalizeAssignsNumberTotalsSnapshotsHashAndAudit(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$doc = $this->draft($company, $customer, [
			['0.5', '0.13', 'S', '19'], ['2.5', '0.13', 'S', '19'], ['7.5', '95', 'S', '20'], ['2', '39.90', 'S', '10'],
		]);

		$final = $this->finalizer->finalize($company->getId(), $doc->getId(), 'alice');

		self::assertSame('RE-2026-0001', $final->getNumber());
		self::assertSame('final', $final->getStatus());
		self::assertSame('alice', $final->getFinalizedBy());
		// 19 %: 0.07 + 0.33 = 0.40 -> 0.076 -> 0.08; 20 %: 712.50 -> 142.50; 10 %: 79.80 -> 7.98
		self::assertSame(79270, $final->getNetTotal());
		self::assertSame(15056, $final->getTaxTotal());
		self::assertSame(94326, $final->getGrossTotal());
		self::assertSame(64, strlen((string)$final->getContentHash()));
		self::assertSame('Beispiel GmbH', json_decode((string)$final->getCustomerSnapshot(), true)['name']);
		self::assertSame('ATU12345678', json_decode((string)$final->getCompanySnapshot(), true)['vat_id']);
		self::assertCount(3, Server::get(DocumentTaxMapper::class)->findByDocument($company->getId(), $doc->getId()));

		$entries = Server::get(\OCA\Faktura\Db\AuditLogEntryMapper::class)->findByEntity($company->getId(), 'document', $doc->getId());
		self::assertCount(1, $entries);
		self::assertSame('finalize', $entries[0]->getAction());
		self::assertNull($this->audit->verify($company->getId()));
	}

	public function testNumbersAreGaplessAcrossFailuresAndYears(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$line = [['1', '100', 'S', '20']];

		self::assertSame('RE-2026-0001', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line)->getId(), 'u')->getNumber());

		// Failing finalizations must not consume a number
		$this->assertFinalizationFails('lines', $company, $this->draft($company, $customer, []));
		$this->assertFinalizationFails('customer', $company, $this->draft($company, null, $line));
		$this->assertFinalizationFails('vat', $company, $this->draft($company, $customer, [['1', '100', 'S', '0']]));

		self::assertSame('RE-2026-0002', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line)->getId(), 'u')->getNumber());
		self::assertSame('RE-2027-0001', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line, '2027-01-02')->getId(), 'u')->getNumber());

		// Another company has its own ranges
		[$other, $otherCustomer] = $this->companyWithCustomer();
		self::assertSame('RE-2026-0001', $this->finalizer->finalize($other->getId(), $this->draft($other, $otherCustomer, $line)->getId(), 'u')->getNumber());
	}

	public function testCannotFinalizeTwice(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$doc = $this->draft($company, $customer, [['1', '100', 'S', '20']]);
		$this->finalizer->finalize($company->getId(), $doc->getId(), 'u');
		$this->assertFinalizationFails('status', $company, $doc);
	}

	public function testCreditNoteNeedsFinalizedInvoiceAndHasOwnRange(): void {
		[$company, $customer] = $this->companyWithCustomer();
		// Credit notes carry positive amounts; type 381 implies the sign
		$line = [['1', '100', 'S', '20']];
		$this->assertFinalizationFails('reference', $company, $this->draft($company, $customer, $line, type: 'credit_note'));

		$draftInvoice = $this->draft($company, $customer, [['1', '100', 'S', '20']]);
		$this->assertFinalizationFails('reference', $company, $this->draft($company, $customer, $line, type: 'credit_note', ref: $draftInvoice->getId()));

		$invoice = $this->finalizer->finalize($company->getId(), $draftInvoice->getId(), 'u');
		$credit = $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line, type: 'credit_note', ref: $invoice->getId())->getId(), 'u');
		self::assertSame('RK-2026-0001', $credit->getNumber());
		self::assertSame(12000, $credit->getGrossTotal());

		$this->assertFinalizationFails('total', $company, $this->draft($company, $customer, [['-1', '100', 'S', '20']], type: 'credit_note', ref: $invoice->getId()));
		$this->assertFinalizationFails('total', $company, $this->draft($company, $customer, [['-1', '100', 'S', '20']]));
	}

	public function testSmallBusinessMustNotChargeVat(): void {
		[$company, $customer] = $this->companyWithCustomer(smallBusiness: true);
		$this->assertFinalizationFails('vat', $company, $this->draft($company, $customer, [['1', '100', 'S', '20']]));
		$final = $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, [['1', '100', 'E', '0']])->getId(), 'u');
		self::assertSame(0, $final->getTaxTotal());
		self::assertSame(10000, $final->getGrossTotal());
	}

	public function testCustomPatternWithoutYearCountsContinuously(): void {
		[$company, $customer] = $this->companyWithCustomer();
		Server::get(NumberRangeService::class)->setPattern($company->getId(), 'invoice', 'R{NNNNN}');
		$line = [['1', '1', 'S', '20']];
		self::assertSame('R00001', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line, '2026-12-31')->getId(), 'u')->getNumber());
		self::assertSame('R00002', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line, '2027-01-01')->getId(), 'u')->getNumber());
	}

	public function testAuditChainDetectsTampering(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$line = [['1', '100', 'S', '20']];
		for ($i = 0; $i < 3; $i++) {
			$this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line)->getId(), 'u');
		}
		self::assertNull($this->audit->verify($company->getId()));

		$entries = Server::get(\OCA\Faktura\Db\AuditLogEntryMapper::class)->findAllInCompany($company->getId());
		$qb = $this->db->getQueryBuilder();
		$qb->update('faktura_audit_log')
			->set('payload', $qb->createNamedParameter('{"gross_total":1}'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($entries[1]->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		self::assertSame($entries[1]->getId(), $this->audit->verify($company->getId()));

		// Deleting an entry is detected at its successor
		$qb = $this->db->getQueryBuilder();
		$qb->delete('faktura_audit_log')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($entries[0]->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		self::assertSame($entries[1]->getId(), $this->audit->verify($company->getId()));
	}

	public function testConcurrentFinalizationsGetDistinctGaplessNumbers(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$ids = [];
		for ($i = 0; $i < 8; $i++) {
			$ids[] = $this->draft($company, $customer, [['1', '10', 'S', '20']])->getId();
		}
		$script = __DIR__ . '/../Fixtures/finalize.php';
		$procs = [];
		foreach ($ids as $id) {
			$procs[] = proc_open([PHP_BINARY, $script, (string)$company->getId(), (string)$id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			$outputs[] = $pipes;
		}
		$numbers = [];
		$failures = [];
		foreach ($procs as $i => $proc) {
			$out = trim(stream_get_contents($outputs[$i][1]));
			$err = stream_get_contents($outputs[$i][2]);
			if (proc_close($proc) === 0) {
				$numbers[] = $out;
			} else {
				$failures[] = $err;
			}
		}
		$isSqlite = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE;
		if (!$isSqlite) {
			self::assertSame([], $failures, 'Concurrent finalization failed');
		}
		// SQLite cannot write concurrently ("database is locked"); such requests
		// fail cleanly and roll back. Nextcloud does not support SQLite for
		// multi-user production use. Either way the numbers must stay gapless.
		foreach ($failures as $err) {
			self::assertStringContainsString('database is locked', $err);
		}
		sort($numbers);
		self::assertNotEmpty($numbers);
		self::assertSame(array_map(static fn (int $n) => sprintf('RE-2026-%04d', $n), range(1, count($numbers))), $numbers);
		self::assertNull($this->audit->verify($company->getId()));
	}
}
