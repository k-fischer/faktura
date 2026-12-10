<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Db;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\SepaMandate;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\Payment\Sepa\DirectDebitMandate;
use OCA\Faktura\Payment\Sepa\MandateLifecycle;
use OCA\Faktura\Payment\Sepa\Scheme;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Requires migration Version000700Date20261210000000 to have run.
 */
final class SepaMandateMapperTest extends TestCase {
	private CompanyMapper $companies;
	private SepaMandateMapper $mandates;
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$this->companies = Server::get(CompanyMapper::class);
		$this->mandates = Server::get(SepaMandateMapper::class);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ($this->companyIds as $id) {
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_sepa_mandates')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
	}

	private function company(): Company {
		$c = new Company();
		$c->setName('Mandate Test GmbH');
		$c->setCountryCode('DE');
		$c->setCurrency('EUR');
		$c->setCreatedAt(time());
		$c->setUpdatedAt(time());
		$c = $this->companies->insert($c);
		$this->companyIds[] = $c->getId();
		return $c;
	}

	private function mandate(int $companyId, int $customerId, string $reference, string $status = SepaMandate::STATUS_ACTIVE, string $signedOn = '2026-01-15'): SepaMandate {
		$m = new SepaMandate();
		$m->setCompanyId($companyId);
		$m->setCustomerId($customerId);
		$m->setMandateReference($reference);
		$m->setDebtorName('Jürgen Groß');
		$m->setDebtorIban('DE89370400440532013000');
		$m->setDebtorBic(null);
		$m->setSignedOn($signedOn);
		$m->setScheme(SepaMandate::SCHEME_CORE);
		$m->setMandateType(SepaMandate::TYPE_RECURRING);
		$m->setSequenceState(SepaMandate::SEQUENCE_FIRST);
		$m->setStatus($status);
		$m->setCreatedAt(time());
		$m->setUpdatedAt(time());
		return $this->mandates->insert($m);
	}

	public function testRoundTripAndConversion(): void {
		$company = $this->company();
		$m = $this->mandate($company->getId(), 7, 'M-0001');
		$m->setLastUsedOn('2026-11-15');
		$m->setSequenceState(SepaMandate::SEQUENCE_RECURRING);
		$this->mandates->update($m);

		$loaded = $this->mandates->findInCompany($company->getId(), $m->getId());
		$dd = DirectDebitMandate::fromEntity($loaded);
		self::assertSame('2026-01-15', $dd->signedOn);
		self::assertSame('2026-11-15', $dd->lastUsedOn);
		self::assertSame(Scheme::Core, $dd->scheme);
		self::assertSame('Jürgen Groß', $dd->debtorName);
		self::assertNull($dd->debtorBic);
		self::assertTrue(MandateLifecycle::isUsableOn($dd, '2026-12-15'));
	}

	public function testFindActiveByCustomer(): void {
		$company = $this->company();
		$other = $this->company();
		$this->mandate($company->getId(), 7, 'M-OLD', signedOn: '2025-01-01');
		$this->mandate($company->getId(), 7, 'M-NEW', signedOn: '2026-06-01');
		$this->mandate($company->getId(), 7, 'M-REVOKED', SepaMandate::STATUS_REVOKED);
		$this->mandate($company->getId(), 8, 'M-OTHER-CUSTOMER');
		$this->mandate($other->getId(), 7, 'M-OTHER-COMPANY');

		$found = array_map(static fn (SepaMandate $m) => $m->getMandateReference(), $this->mandates->findActiveByCustomer($company->getId(), 7));
		self::assertSame(['M-NEW', 'M-OLD'], $found);
	}

	public function testMandateReferenceIsUniquePerCompany(): void {
		$company = $this->company();
		$this->mandate($company->getId(), 7, 'M-0001');
		try {
			$this->mandate($company->getId(), 8, 'M-0001');
			self::fail('Duplicate mandate reference was accepted');
		} catch (DbException $e) {
			self::assertSame(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION, $e->getReason());
		}
		$other = $this->company();
		self::assertNotNull($this->mandate($other->getId(), 7, 'M-0001')->getId());
	}
}
