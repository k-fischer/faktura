<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Db;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUser;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Money\ScaledDecimal;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Round-trips every column type we rely on through the real database.
 * Runs on SQLite, PostgreSQL and MariaDB in the Docker dev environment.
 */
final class MapperTest extends TestCase {
	private CompanyMapper $companies;
	private DocumentMapper $documents;
	private DocumentLineMapper $lines;
	private CompanyUserMapper $companyUsers;
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$this->companies = Server::get(CompanyMapper::class);
		$this->documents = Server::get(DocumentMapper::class);
		$this->lines = Server::get(DocumentLineMapper::class);
		$this->companyUsers = Server::get(CompanyUserMapper::class);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (['faktura_document_lines', 'faktura_documents', 'faktura_company_users'] as $table) {
			foreach ($this->companyIds as $id) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
		}
		foreach ($this->companyIds as $id) {
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
	}

	private function company(bool $smallBusiness = false): Company {
		$c = new Company();
		$c->setName('Müller & Söhne e.U.');
		$c->setCountryCode('AT');
		$c->setCurrency('EUR');
		$c->setSmallBusiness($smallBusiness);
		$c->setCreatedAt(time());
		$c->setUpdatedAt(time());
		$c = $this->companies->insert($c);
		$this->companyIds[] = $c->getId();
		return $c;
	}

	private function document(int $companyId, ?string $number): Document {
		$d = new Document();
		$d->setCompanyId($companyId);
		$d->setType('invoice');
		$d->setStatus($number === null ? 'draft' : 'final');
		$d->setNumber($number);
		$d->setCurrency('EUR');
		$d->setCountryCode('AT');
		$d->setLanguage('de');
		$d->setCreatedAt(time());
		$d->setUpdatedAt(time());
		return $this->documents->insert($d);
	}

	public function testCompanyRoundTripWithBooleansAndUmlauts(): void {
		$yes = $this->company(true);
		$no = $this->company(false);
		self::assertTrue($this->companies->find($yes->getId())->getSmallBusiness());
		self::assertFalse($this->companies->find($no->getId())->getSmallBusiness());
		self::assertSame('Müller & Söhne e.U.', $this->companies->find($yes->getId())->getName());
	}

	public function testMoneyDatesAndDecimalsSurviveRoundTrip(): void {
		$company = $this->company();
		$doc = $this->document($company->getId(), null);
		$doc->setIssueDate('2026-12-31');
		$doc->setNetTotal(9_000_000_000_000);   // 90 billion EUR in cents, beyond 32 bit
		$doc->setTaxTotal(-123);                  // negative cents (credit notes)
		$this->documents->update($doc);

		$line = new DocumentLine();
		$line->setCompanyId($company->getId());
		$line->setDocumentId($doc->getId());
		$line->setPosition(1);
		$line->setName('Kleinteile');
		$line->setQuantityE6(ScaledDecimal::toInt('1234567890123.123456'));
		$line->setUnitCode('H87');
		$line->setUnitPriceE6(ScaledDecimal::toInt('0.0125'));
		$line->setDiscountPercentE6(ScaledDecimal::toInt('33.333333'));
		$line->setVatCategory('S');
		$line->setVatRateE6(ScaledDecimal::toInt('4.9'));
		$line->setNetAmount(-1);
		$line = $this->lines->insert($line);

		$doc = $this->documents->findInCompany($company->getId(), $doc->getId());
		self::assertSame('2026-12-31', substr((string)$doc->getIssueDate(), 0, 10));
		self::assertSame(9_000_000_000_000, $doc->getNetTotal());
		self::assertSame(-123, $doc->getTaxTotal());

		$line = $this->lines->findInCompany($company->getId(), $line->getId());
		// 19 significant digits: would be truncated by a SQLite DECIMAL (stored as float)
		self::assertSame('1234567890123.123456', ScaledDecimal::toString($line->getQuantityE6()));
		self::assertSame('0.0125', ScaledDecimal::toString($line->getUnitPriceE6()));
		self::assertSame('33.333333', ScaledDecimal::toString($line->getDiscountPercentE6()));
		self::assertSame('4.9', ScaledDecimal::toString($line->getVatRateE6()));
		self::assertSame(-1, $line->getNetAmount());
	}

	public function testReadsAreScopedToTheCompany(): void {
		$a = $this->company();
		$b = $this->company();
		$doc = $this->document($a->getId(), null);

		self::assertSame($doc->getId(), $this->documents->findInCompany($a->getId(), $doc->getId())->getId());
		self::assertCount(1, $this->documents->findAllInCompany($a->getId()));
		self::assertCount(0, $this->documents->findAllInCompany($b->getId()));

		$this->expectException(DoesNotExistException::class);
		$this->documents->findInCompany($b->getId(), $doc->getId());
	}

	public function testDocumentNumberIsUniquePerCompanyAndType(): void {
		$company = $this->company();
		// Drafts have no number; several NULLs must be allowed
		$this->document($company->getId(), null);
		$this->document($company->getId(), null);
		$this->document($company->getId(), 'RE-2026-0001');

		try {
			$this->document($company->getId(), 'RE-2026-0001');
			self::fail('Duplicate invoice number was accepted');
		} catch (DbException $e) {
			self::assertSame(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION, $e->getReason());
		}

		// Same number in another company is fine
		$other = $this->company();
		self::assertNotNull($this->document($other->getId(), 'RE-2026-0001')->getId());
	}

	public function testCompanyUsersByUser(): void {
		$company = $this->company();
		$cu = new CompanyUser();
		$cu->setCompanyId($company->getId());
		$cu->setUserId('faktura-test-user');
		$cu->setRole('owner');
		$cu->setCreatedAt(time());
		$this->companyUsers->insert($cu);

		$found = $this->companyUsers->findByUser('faktura-test-user');
		self::assertCount(1, $found);
		self::assertSame($company->getId(), $found[0]->getCompanyId());
	}
}
