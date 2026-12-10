<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Migration;

use OCA\Faktura\Db\BankAccountMapper;
use OCA\Faktura\Db\BankImport;
use OCA\Faktura\Db\BankImportMapper;
use OCA\Faktura\Migration\Version000930Date20261210093000;
use OCA\Faktura\Service\CompanyService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Existing companies get their first bank account from the company data. */
final class BankAccountsMigrationTest extends TestCase {
	private const USER = 'faktura-bankacc-migration';
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ($this->companyIds as $id) {
			foreach (['faktura_bank_accounts', 'faktura_bank_imports', 'faktura_company_users', 'faktura_audit_log', 'faktura_number_ranges'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
	}

	private function company(array $extra): int {
		$id = Server::get(CompanyService::class)->create(self::USER, $extra + [
			'name' => 'Muster', 'countryCode' => 'AT', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
		$this->companyIds[] = $id;
		return $id;
	}

	public function testSeedsOneAccountPerCompanyWithBankData(): void {
		$db = Server::get(IDBConnection::class);
		$withIban = $this->company(['iban' => 'AT611904300234573201', 'bic' => 'BKAUATWW']);
		$withMapping = $this->company([]);
		$qb = $db->getQueryBuilder();
		$qb->update('faktura_companies')->set('bank_csv_mapping', $qb->createNamedParameter('{"columns":{}}'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($withMapping)))->executeStatement();
		$nothing = $this->company([]);
		$import = new BankImport();
		$import->setCompanyId($withIban);
		$import->setSource('csv');
		$import->setFilename('a.csv');
		$import->setCreatedAt(1);
		$import = Server::get(BankImportMapper::class)->insert($import);

		$migration = new Version000930Date20261210093000($db);
		$migration->postSchemaChange($this->createMock(IOutput::class), fn () => null, []);
		$migration->postSchemaChange($this->createMock(IOutput::class), fn () => null, []);

		$accounts = Server::get(BankAccountMapper::class);
		$a = $accounts->findByCompany($withIban);
		self::assertCount(1, $a, 'idempotent');
		self::assertSame(['Bankkonto', 'AT611904300234573201', 'BKAUATWW'], [$a[0]->getName(), $a[0]->getIban(), $a[0]->getBic()]);
		self::assertSame($a[0]->getId(), Server::get(BankImportMapper::class)->findInCompany($withIban, (int)$import->getId())->getBankAccountId());
		$b = $accounts->findByCompany($withMapping);
		self::assertCount(1, $b);
		self::assertSame('{"columns":{}}', $b[0]->getCsvMapping());
		self::assertSame([], $accounts->findByCompany($nothing));
	}
}
