<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\BackupService;
use OCA\Faktura\Service\CompanyDeletionService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentFinalizer;
use OCA\Faktura\Service\DunningAutoService;
use OCA\Faktura\Service\LockService;
use OCA\Faktura\Service\MemberService;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Deleting a company against the real database and files. */
final class CompanyDeletionServiceTest extends TestCase {
	private const USER = 'faktura-delete-owner';
	private const OTHER = 'faktura-delete-other';
	private const NAME = 'Probe & Söhne e.U.';

	private CompanyDeletionService $deletion;
	/** @var list<int> */
	private array $created = [];
	private int $companyId;
	private Folder $files;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::USER, self::OTHER] as $user) {
			if (!$users->userExists($user)) {
				$users->createUser($user, 'Test-Password-' . bin2hex(random_bytes(8)));
			}
		}
		$this->deletion = Server::get(CompanyDeletionService::class);
		$this->companyId = $this->company(self::NAME);
		$this->files = Server::get(IRootFolder::class)->getUserFolder(self::USER);
	}

	protected function tearDown(): void {
		foreach ($this->created as $id) {
			foreach (array_keys(BackupTables::TABLES) as $table) {
				$qb = Server::get(IDBConnection::class)->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
		}
		foreach ($this->files->getDirectoryListing() as $node) {
			if (str_starts_with($node->getName(), 'Faktura')) {
				$node->delete();
			}
		}
	}

	private function company(string $name): int {
		return $this->created[] = Server::get(CompanyService::class)->create(self::USER, [
			'name' => $name, 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'iban' => 'AT611904300234573201',
			'email' => 'office@backup.example', 'phone' => '+43 1 234567', 'currency' => 'EUR',
		])->getId();
	}

	/** @return array<string, int> table => rows of the company, without empty ones */
	private function rows(int $companyId): array {
		$rows = [];
		foreach (array_keys(BackupTables::TABLES) as $table) {
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$result = $qb->select($qb->func()->count('*'))->from($table)
				->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($companyId)))->executeQuery();
			$rows[$table] = (int)$result->fetchOne();
			$result->closeCursor();
		}
		return array_filter($rows);
	}

	private function finalizedInvoice(): Document {
		$cu = new Customer();
		$cu->setCompanyId($this->companyId);
		$cu->setCustomerNumber('K-1');
		$cu->setKind('business');
		$cu->setName('=Beispiel GmbH');
		$cu->setStreet('Ring 5');
		$cu->setPostalCode('80331');
		$cu->setCity('München');
		$cu->setCountryCode('DE');
		$cu->setCreatedAt(time());
		$cu->setUpdatedAt(time());
		$cu = Server::get(CustomerMapper::class)->insert($cu);

		$d = new Document();
		$d->setCompanyId($this->companyId);
		$d->setType('invoice');
		$d->setStatus('draft');
		$d->setCustomerId($cu->getId());
		$d->setIssueDate('2026-12-09');
		$d->setServiceDateFrom('2026-12-01');
		$d->setServiceDateTo('2026-12-01');
		$d->setDueDate('2026-12-23');
		$d->setCurrency('EUR');
		$d->setCountryCode('AT');
		$d->setLanguage('de');
		$d->setCreatedAt(time());
		$d->setUpdatedAt(time());
		$d = Server::get(DocumentMapper::class)->insert($d);

		$l = new DocumentLine();
		$l->setCompanyId($this->companyId);
		$l->setDocumentId($d->getId());
		$l->setPosition(1);
		$l->setName('Beratung');
		$l->setQuantityE6(ScaledDecimal::toInt('7.5'));
		$l->setUnitCode('HUR');
		$l->setUnitPriceE6(ScaledDecimal::toInt('95'));
		$l->setVatCategory('S');
		$l->setVatRateE6(ScaledDecimal::toInt('20'));
		Server::get(DocumentLineMapper::class)->insert($l);

		$doc = Server::get(DocumentFinalizer::class)->finalize($this->companyId, $d->getId(), self::USER);
		Server::get(DocumentExportService::class)->export($this->companyId, $doc->getId(), self::USER);
		return $doc;
	}

	public function testDeletesEverythingButTheFilesAndCanBeRestored(): void {
		$invoice = $this->finalizedInvoice();
		$otherCompany = $this->company('Bleibt GmbH');
		Server::get(CustomerService::class)->create(self::USER, $otherCompany, ['name' => 'Kunde', 'kind' => 'business', 'countryCode' => 'AT']);
		$kept = $this->rows($otherCompany);
		Server::get(MemberService::class)->add(self::USER, $this->companyId, self::OTHER, 'viewer');
		$config = Server::get(IAppConfig::class);
		$config->setValueString(Application::APP_ID, DunningAutoService::CONFIG_STATE . $this->companyId, '{}');

		self::assertSame(
			['invoices' => 1, 'expenses' => 0, 'cashEntries' => 0, 'retentionYears' => 7, 'backupFolder' => 'Faktura/Sicherungen', 'archiveUser' => null, 'otherMembers' => 1],
			$this->deletion->preview(self::USER, $this->companyId),
		);
		$pdf = $this->files->getFirstNodeById((int)Server::get(DocumentMapper::class)->findInCompany($this->companyId, $invoice->getId())->getPdfFileId());
		self::assertNotNull($pdf);

		$backup = $this->deletion->delete(self::USER, $this->companyId, self::NAME)['backup'];

		self::assertSame([], $this->rows($this->companyId));
		self::assertSame($kept, $this->rows($otherCompany));
		self::assertFalse($config->hasKey(Application::APP_ID, DunningAutoService::CONFIG_STATE . $this->companyId));
		self::assertNotNull($this->files->getFirstNodeById($pdf->getId()));

		$restored = Server::get(BackupService::class)->restore(self::USER, $backup);
		$this->created[] = $restored['companyId'];
		self::assertSame([], $restored['warnings']);
		$documents = Server::get(DocumentMapper::class)->findAllInCompany($restored['companyId']);
		self::assertSame([$invoice->getNumber()], array_map(static fn (Document $d) => $d->getNumber(), $documents));
	}

	public function testNeedsAnOwnerAndTheName(): void {
		Server::get(MemberService::class)->add(self::USER, $this->companyId, self::OTHER, 'member');
		$before = $this->rows($this->companyId);
		foreach ([[self::OTHER, self::NAME, ForbiddenException::class], [self::USER, 'Probe', ValidationException::class], [self::USER, '', ValidationException::class]] as [$user, $name, $expected]) {
			try {
				$this->deletion->delete($user, $this->companyId, $name);
				self::fail('Deleted');
			} catch (ForbiddenException|ValidationException $e) {
				self::assertInstanceOf($expected, $e);
			}
		}
		self::assertSame($before, $this->rows($this->companyId));
		self::assertFalse($this->files->nodeExists('Faktura/Sicherungen'));
	}

	public function testNothingIsDeletedWithoutABackup(): void {
		// A file where the folder should be
		$this->files->newFile('Faktura', 'x');
		try {
			$this->deletion->delete(self::USER, $this->companyId, self::NAME);
			self::fail('Deleted');
		} catch (FinalizationException $e) {
			self::assertSame('backup_failed', $e->reason);
		}
		self::assertArrayHasKey('faktura_companies', $this->rows($this->companyId));
	}

	public function testNothingIsDeletedWhenAnotherBackupIsRunning(): void {
		$locks = new LockService(Server::get(IDBConnection::class), Server::get(\OCP\AppFramework\Utility\ITimeFactory::class));
		self::assertTrue($locks->acquire('backup/' . $this->companyId));
		try {
			$this->deletion->delete(self::USER, $this->companyId, self::NAME);
			self::fail('Deleted');
		} catch (ValidationException) {
			self::assertArrayHasKey('faktura_companies', $this->rows($this->companyId));
		} finally {
			$locks->release('backup/' . $this->companyId);
		}
	}

	/** Something recorded while the backup is written may be missing in it. */
	public function testNothingIsDeletedWhenTheCompanyChangedMeanwhile(): void {
		$entries = $this->createMock(AuditLogEntryMapper::class);
		$old = new \OCA\Faktura\Db\AuditLogEntry();
		$old->setHash(str_repeat('0', 64));
		$entries->method('findLatest')->willReturnOnConsecutiveCalls($old, Server::get(AuditLogEntryMapper::class)->findLatest($this->companyId));
		$arguments = [];
		foreach ((new \ReflectionMethod(CompanyDeletionService::class, '__construct'))->getParameters() as $p) {
			$type = (string)$p->getType();
			$arguments[] = $type === AuditLogEntryMapper::class ? $entries : Server::get($type);
		}
		try {
			(new CompanyDeletionService(...$arguments))->delete(self::USER, $this->companyId, self::NAME);
			self::fail('Deleted');
		} catch (FinalizationException $e) {
			self::assertSame('changed', $e->reason);
		}
		self::assertArrayHasKey('faktura_companies', $this->rows($this->companyId));
	}
}
