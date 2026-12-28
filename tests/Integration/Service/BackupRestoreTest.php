<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupRestorer;
use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Backup\BackupVerifier;
use OCA\Faktura\Backup\BackupWriter;
use OCA\Faktura\Command\BackupRestore;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\InboxSourceMapper;
use OCA\Faktura\Db\NumberRangeMapper;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\BackupService;
use OCA\Faktura\Service\CashBookService;
use OCA\Faktura\Service\ChangedFigures;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentFinalizer;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\DunningService;
use OCA\Faktura\Service\ExpenseParts;
use OCA\Faktura\Service\InboxService;
use OCA\Faktura\Service\LockService;
use OCA\Faktura\Service\NumberRangeService;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Tests\Integration\LocalClock;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use ZipArchive;

/** Backup, restore as a new company, compare. */
final class BackupRestoreTest extends TestCase {
	private const USER = 'faktura-restore-test';
	private const OTHER = 'faktura-restore-other';

	private int $companyId;
	/** @var list<int> */
	private array $restored = [];
	private Folder $files;
	/** @var list<string> */
	private array $temp = [];

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::USER, self::OTHER] as $user) {
			if (!$users->userExists($user)) {
				$users->createUser($user, 'Test-Password-' . bin2hex(random_bytes(8)));
			}
		}
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Restore Test e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'iban' => 'AT611904300234573201',
			'email' => 'office@restore.example', 'phone' => '+43 1 234567', 'currency' => 'EUR',
		])->getId();
		$this->files = Server::get(IRootFolder::class)->getUserFolder(self::USER);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ([$this->companyId, ...$this->restored] as $id) {
			foreach (array_keys(BackupTables::TABLES) as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
		}
		foreach ([self::USER, self::OTHER] as $user) {
			$folder = Server::get(IRootFolder::class)->getUserFolder($user);
			foreach ($folder->getDirectoryListing() as $node) {
				if (str_starts_with($node->getName(), 'Faktura')) {
					$node->delete();
				}
			}
		}
		foreach ($this->temp as $path) {
			@unlink($path);
		}
	}

	private function finalizedInvoice(): Document {
		$cu = new Customer();
		$cu->setCompanyId($this->companyId);
		$cu->setCustomerNumber('K-1');
		$cu->setKind('business');
		$cu->setName('Beispiel GmbH');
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

	private function backup(): string {
		$result = Server::get(BackupWriter::class)->write($this->companyId, self::USER);
		$this->temp[] = $result['path'];
		return $result['path'];
	}

	private function restore(string $zip, string $user): array {
		$result = Server::get(BackupRestorer::class)->restore($zip, $user, (string)hash_file('sha256', $zip));
		$this->restored[] = $result['companyId'];
		return $result;
	}

	public function testRestoreKeepsDocumentsFilesAndAuditChain(): void {
		$invoice = $this->finalizedInvoice();
		Server::get(PaymentService::class)->record($this->companyId, $invoice->getId(), 5000, '2026-12-10', 'transfer', 'Teilzahlung', null, self::USER, requestId: 'run-1');
		$draft = Server::get(DocumentService::class)->derive(self::USER, $this->companyId, $invoice->getId(), 'credit_note');
		$credit = Server::get(DocumentFinalizer::class)->finalize($this->companyId, $draft->getId(), self::USER);
		$zip = $this->backup();

		$inspect = Server::get(BackupRestorer::class)->inspect($zip, self::OTHER);
		self::assertTrue($inspect['ok'], implode(', ', $inspect['errors']));
		self::assertSame('Faktura', $inspect['folder']);

		$result = $this->restore($zip, self::OTHER);
		$newId = $result['companyId'];
		self::assertNotSame($this->companyId, $newId);
		self::assertSame('Faktura', $result['folder']);
		self::assertSame('Restore Test e.U.', $result['name']);

		$company = Server::get(CompanyMapper::class)->find($newId);
		self::assertSame(self::OTHER, $company->getArchiveUserId());
		// A file cannot make somebody a member
		$roles = [];
		foreach (Server::get(CompanyUserMapper::class)->findByCompany($newId) as $m) {
			$roles[$m->getUserId()] = $m->getRole();
		}
		self::assertSame(['faktura-restore-other' => 'owner'], $roles);

		$docs = Server::get(DocumentMapper::class);
		$old = [$docs->findInCompany($this->companyId, $invoice->getId()), $docs->findInCompany($this->companyId, $credit->getId())];
		$new = [];
		foreach ($old as $o) {
			$match = array_values(array_filter($docs->findAllInCompany($newId), static fn (Document $d) => $d->getNumber() === $o->getNumber()));
			self::assertCount(1, $match, (string)$o->getNumber());
			$n = $match[0];
			self::assertSame($o->getContentHash(), $n->getContentHash());
			self::assertSame($o->getGrossTotal(), $n->getGrossTotal());
			self::assertSame($o->getStatus(), $n->getStatus());
			self::assertSame($o->getCustomerSnapshot(), $n->getCustomerSnapshot());
			$new[] = $n;
		}
		// References point to the new rows
		self::assertSame($new[0]->getId(), $new[1]->getReferencedDocumentId());
		self::assertNotSame($old[0]->getCustomerId(), $new[0]->getCustomerId());
		$payments = Server::get(PaymentMapper::class)->findByDocument($newId, $new[0]->getId());
		self::assertCount(1, $payments);
		self::assertSame(5000, $payments[0]->getAmount());
		self::assertSame('run-1', $payments[0]->getRequestKey());
		self::assertCount(1, Server::get(DocumentLineMapper::class)->findByDocument($newId, $new[0]->getId()));

		// The archived PDF is in the restoring user's files, byte for byte
		$pdf = Server::get(IRootFolder::class)->getUserFolder(self::OTHER)->getFirstNodeById((int)$new[0]->getPdfFileId());
		self::assertInstanceOf(File::class, $pdf);
		$original = $this->files->getFirstNodeById((int)$old[0]->getPdfFileId());
		self::assertInstanceOf(File::class, $original);
		self::assertSame(hash('sha256', $original->getContent()), hash('sha256', $pdf->getContent()));
		self::assertStringStartsWith('/' . self::OTHER . '/files/Faktura/Rechnungen/', $pdf->getPath());

		// The audit chain verifies and ends with the restore
		self::assertNull(Server::get(AuditLogService::class)->verify($newId));
		$latest = Server::get(AuditLogEntryMapper::class)->findLatest($newId);
		self::assertSame('restore', $latest->getAction());
		self::assertSame($this->companyId, json_decode((string)$latest->getPayload(), true)['originalCompanyId']);

		// Numbering continues
		$next = Server::get(DocumentService::class)->create(self::OTHER, $newId, [
			'type' => 'invoice', 'customerId' => $new[0]->getCustomerId(),
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'HUR', 'unitPrice' => '95', 'vatRateKey' => 'standard']],
		]);
		$next = Server::get(DocumentFinalizer::class)->finalize($newId, $next->getId(), self::OTHER);
		self::assertNotSame($new[0]->getNumber(), $next->getNumber());
		self::assertNull(Server::get(AuditLogService::class)->verify($newId));

		// A backup of the restored company restores again, chain intact
		$originalId = $this->companyId;
		$this->companyId = $newId;
		$zip = $this->backup();
		$this->companyId = $originalId;
		$again = $this->restore($zip, self::OTHER);
		self::assertSame('Faktura (wiederhergestellt)', $again['folder']);
		self::assertNull(Server::get(AuditLogService::class)->verify($again['companyId']));
	}

	/** Customers get new ids, their debtor accounts and what is known about earlier exports stay. */
	public function testTheAccountingExportOfARestoredBackupIsTheSame(): void {
		$invoice = $this->finalizedInvoice();
		$other = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Zweite GmbH', 'countryCode' => 'AT', 'street' => 'Weg 1', 'postalCode' => '1010', 'city' => 'Wien']);
		$documents = Server::get(DocumentService::class);
		$discounted = (int)$documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $other->getId(), 'issueDate' => '2026-12-10', 'discountPercent' => '2', 'discountDays' => 14,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'HUR', 'unitPrice' => '95', 'vatRateKey' => 'standard']],
		])->getId();
		$documents->finalize(self::USER, $this->companyId, $discounted);
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $discounted, ['amount' => '111.72', 'paidOn' => '2026-12-12', 'withDiscount' => true]);
		Server::get(PaymentService::class)->record($this->companyId, $invoice->getId(), 5000, '2026-12-10', 'transfer', null, null, self::USER);
		$service = Server::get(AccountingExportService::class);
		$service->updateSettings(self::USER, $this->companyId, ['chart' => 'EKR', 'personalDebtors' => true, 'firstDebtorAccount' => '20001']);
		$before = $service->export(self::USER, $this->companyId, 'rzl', 2026, '12');
		self::assertStringContainsString('20001', $before['content']);
		self::assertStringContainsString('20002', $before['content']);

		$restored = $this->restore($this->backup(), self::USER)['companyId'];
		$after = $service->export(self::USER, $restored, 'rzl', 2026, '12');
		self::assertSame($before['content'], $after['content']);
		// Two invoices, two payments and the cash discount
		self::assertSame(5, $after['count']);
		self::assertStringContainsString('Skonto', $after['content']);
	}

	/** A backup from before the rule that a credit note takes a cash discount back */
	public function testStoredAmountsOfOldCreditNotesAreCorrected(): void {
		$invoice = $this->finalizedInvoice();
		Server::get(PaymentService::class)->record($this->companyId, $invoice->getId(), 83790, '2026-12-10', 'transfer', null, null, self::USER, discount: 1710);
		$documents = Server::get(DocumentService::class);
		$credit = $documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, (int)$invoice->getId(), 'credit_note')->getId());
		self::assertSame([85500, 1710], [$credit->getGrossTotal(), $credit->getPaidTotal()]);
		$credit->setPaidTotal(0);
		$credit->setPaymentStatus('open');
		$mapper = Server::get(DocumentMapper::class);
		$mapper->update($credit);

		$restored = $this->restore($this->backup(), self::USER)['companyId'];
		$new = array_values(array_filter($mapper->findAllInCompany($restored), static fn (Document $d): bool => $d->getType() === 'credit_note'));
		self::assertSame([1710, 'partial'], [$new[0]->getPaidTotal(), $new[0]->getPaymentStatus()]);
	}

	/** The reports then name the periods whose figures are calculated in another way since 0.13. */
	public function testABackupOfVersion012BringsItsOldFiguresAlong(): void {
		$changedAt = fn (string $zip): ?int => Server::get(CompanyMapper::class)->find($this->restore($zip, self::USER)['companyId'])->getFiguresChangedAt();
		self::assertNull($changedAt($this->backup()));

		$old = fn (string $version): string => $this->withoutFiguresChangedAt($this->backup(), $version);
		self::assertSame((int)strtotime('2026-12-20T10:00:00Z') + 1, $changedAt($old('0.12.0')));

		$config = Server::get(IAppConfig::class);
		$since = $config->getValueInt('faktura', ChangedFigures::SINCE);
		try {
			$config->deleteKey('faktura', ChangedFigures::SINCE);
			self::assertNull($changedAt($old('0.13.0')), 'never updated');
			$config->setValueInt('faktura', ChangedFigures::SINCE, 1000);
			self::assertSame(1000, $changedAt($old('0.13.0')));
		} finally {
			$config->setValueInt('faktura', ChangedFigures::SINCE, $since);
		}

		$mapper = Server::get(CompanyMapper::class);
		$company = $mapper->find($this->companyId);
		$company->setFiguresChangedAt(2000);
		$mapper->update($company);
		self::assertSame(2000, $changedAt($this->backup()));
	}

	/** As if an earlier version had written the backup */
	private function withoutFiguresChangedAt(string $path, string $version): string {
		$zip = new ZipArchive();
		$zip->open($path);
		$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
		$name = $manifest['tables']['faktura_companies']['json'];
		$rows = json_decode((string)$zip->getFromName($name), true);
		unset($rows[0]['figures_changed_at']);
		$content = (string)json_encode($rows);
		$zip->addFromString($name, $content);
		$manifest['sha256'][$name] = hash('sha256', $content);
		$manifest['app']['version'] = $version;
		$manifest['createdAt'] = '2026-12-20T10:00:00Z';
		$zip->addFromString('manifest.json', (string)json_encode($manifest));
		$zip->close();
		return $path;
	}

	public function testRestoredCashBookIsCompleteAndIntact(): void {
		$cashBook = Server::get(CashBookService::class);
		$last = LocalClock::date('Y-m', 'first day of last month');
		$cashBook->start(self::USER, $this->companyId, ['startDate' => $last . '-01', 'openingBalance' => '100']);
		$invoice = $this->finalizedInvoice();
		$payment = Server::get(PaymentService::class)->record($this->companyId, $invoice->getId(), 5000, $last . '-10', 'cash', null, null, self::USER);
		Server::get(PaymentService::class)->reverse(self::USER, $this->companyId, $invoice->getId(), (int)$payment->getId(), null, 'Tippfehler');
		$cashBook->count(self::USER, $this->companyId, ['date' => $last . '-11', 'counted' => '90', 'bookAs' => 'difference']);
		$before = $cashBook->close(self::USER, $this->companyId, $last);

		$newId = $this->restore($this->backup(), self::OTHER)['companyId'];
		$after = $cashBook->month(self::OTHER, $newId, $last);
		self::assertTrue($after['intact']);
		self::assertTrue($after['complete']);
		self::assertSame(9000, $after['closingBalance']);
		foreach (['number', 'amount', 'balance', 'reversed', 'text'] as $column) {
			self::assertSame(array_column($before['entries'], $column), array_column($after['entries'], $column));
		}
		// Reversal and payment point to the new rows
		self::assertSame($after['entries'][0]['id'], $after['entries'][1]['reversesId']);
		self::assertNotSame($before['entries'][0]['documentId'], $after['entries'][0]['documentId']);
		self::assertSame($cashBook->pdf(self::USER, $this->companyId, $last)['content'], $cashBook->pdf(self::OTHER, $newId, $last)['content']);
		$cashBook->add(self::OTHER, $newId, ['type' => 'private_deposit', 'amount' => '1']);
	}

	/** A restored folder source must never read the files of the user it belonged to. */
	public function testRestoredInboxSourcesBelongToTheRestoringUser(): void {
		$this->files->newFolder('Faktura-Privat')->newFile('privat.pdf', '%PDF-1.4 private');
		$inbox = Server::get(InboxService::class);
		$inbox->create(self::USER, $this->companyId, ['type' => 'folder', 'name' => 'Belege', 'settings' => ['path' => 'Faktura-Privat']]);

		$newId = $this->restore($this->backup(), self::OTHER)['companyId'];
		$sources = Server::get(InboxSourceMapper::class)->findAllInCompany($newId);
		self::assertCount(1, $sources);
		$inbox->runNow(self::OTHER, $newId, (int)$sources[0]->getId());

		self::assertCount(0, Server::get(ExpenseMapper::class)->findAllInCompany($newId));
		self::assertSame(self::OTHER, $sources[0]->getUserId());
		self::assertFalse((bool)$sources[0]->getEnabled());
	}

	public function testDamagedBackupIsRejectedAndNothingIsCreated(): void {
		$this->finalizedInvoice();
		$zip = $this->backup();
		$z = new ZipArchive();
		$z->open($zip);
		$z->addFromString('data/documents.json', '[]');
		$z->close();
		$before = count(Server::get(CompanyMapper::class)->findAllIds());
		try {
			$this->restore($zip, self::OTHER);
			self::fail('Damaged backup restored');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('file', $e->errors);
		}
		self::assertSame($before, count(Server::get(CompanyMapper::class)->findAllIds()));
		self::assertFalse(Server::get(IRootFolder::class)->getUserFolder(self::OTHER)->nodeExists('Faktura'));
	}

	/** @return array<string, array{callable(ZipArchive): void, string}> */
	public static function oversizedBackups(): array {
		return [
			'unpacks to far more than its size' => [static function (ZipArchive $zip): void {
				$zip->addFromString('files/zeros.pdf', str_repeat("\0", 120 * 1024 * 1024));
			}, 'far too large'],
			'one file listed many times' => [static function (ZipArchive $zip): void {
				$index = json_decode((string)$zip->getFromName('files.json'), true);
				$stored = array_values(array_filter($index, static fn (array $e): bool => isset($e['path'])))[0];
				$content = (string)json_encode([...$index, ['fileId' => 999999] + $stored]);
				$zip->addFromString('files.json', $content);
				$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
				$manifest['sha256']['files.json'] = hash('sha256', $content);
				$zip->addFromString('manifest.json', (string)json_encode($manifest));
			}, 'more than once'],
			// Its checksum and length are not compared with anything
			'a file that is not in the manifest' => [static function (ZipArchive $zip): void {
				$zip->addFromString('files/_other/1-scan.pdf', 'x');
				$index = json_decode((string)$zip->getFromName('files.json'), true);
				$content = (string)json_encode([...$index, ['fileId' => 999999, 'path' => 'files/_other/1-scan.pdf']]);
				$zip->addFromString('files.json', $content);
				$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
				$manifest['sha256']['files.json'] = hash('sha256', $content);
				$zip->addFromString('manifest.json', (string)json_encode($manifest));
			}, 'Not listed in the manifest'],
		];
	}

	#[DataProvider('oversizedBackups')]
	public function testABackupThatWouldFillTheStorageIsRejected(callable $change, string $error): void {
		$this->finalizedInvoice();
		$path = $this->backup();
		$zip = new ZipArchive();
		$zip->open($path);
		$change($zip);
		$zip->close();
		$this->expectException(ValidationException::class);
		try {
			$this->restore($path, self::OTHER);
		} catch (ValidationException $e) {
			self::assertStringContainsString($error, $e->errors['file']);
			throw $e;
		}
	}

	/** The sizes in a ZIP can be wrong, so that the total looks small. */
	public function testAFileLongerThanTheZipSaysIsRejected(): void {
		$path = $this->backup();
		$name = 'files/_other/999999-scan.pdf';
		$content = str_repeat("\0", 1 << 20);
		$zip = new ZipArchive();
		$zip->open($path);
		$zip->addFromString($name, $content);
		$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
		$manifest['sha256'][$name] = hash('sha256', $content);
		$zip->addFromString('manifest.json', (string)json_encode($manifest));
		$zip->close();
		$data = (string)file_get_contents($path);
		foreach ([["PK\x03\x04", 22, 30], ["PK\x01\x02", 24, 46]] as [$signature, $sizeAt, $nameAt]) {
			for ($at = 0; ($at = strpos($data, $signature, $at)) !== false; $at += 4) {
				if (substr($data, $at + $nameAt, strlen($name)) === $name) {
					$data = substr_replace($data, pack('V', 16), $at + $sizeAt, 4);
				}
			}
		}
		file_put_contents($path, $data);
		$check = \OCA\Faktura\Backup\BackupVerifier::verify($path);
		self::assertFalse($check['ok']);
		self::assertStringContainsString($name, implode(' ', $check['errors']));
	}

	public function testRestoreFromUserFilesViaService(): void {
		$this->finalizedInvoice();
		$zip = $this->backup();
		$this->files->newFolder('Faktura-Upload')->newFile('backup.zip', (string)file_get_contents($zip));
		$service = Server::get(BackupService::class);
		$check = $service->inspectRestore(self::USER, 'Faktura-Upload/backup.zip');
		self::assertTrue($check['ok']);
		// The original company still uses "Faktura"
		self::assertSame('Faktura (wiederhergestellt)', $check['folder']);
		$result = $service->restore(self::USER, 'Faktura-Upload/backup.zip');
		$this->restored[] = $result['companyId'];
		self::assertSame('Faktura (wiederhergestellt)', Server::get(CompanyMapper::class)->find($result['companyId'])->getReceiptsFolder());
		self::assertTrue($this->files->nodeExists('Faktura (wiederhergestellt)/Rechnungen'));

		$this->expectException(ValidationException::class);
		$service->inspectRestore(self::USER, 'Faktura-Upload/missing.zip');
	}

	/** Inserts a row with neutral values, for leftovers no service would create. */
	private function rawRow(string $table, array $values): int {
		$db = Server::get(IDBConnection::class);
		$class = BackupTables::TABLES[$table];
		$entity = new $class();
		$qb = $db->getQueryBuilder();
		$qb->insert($table);
		foreach ($entity->getFieldTypes() as $property => $type) {
			$column = $entity->propertyToColumn($property);
			if ($column === 'id') {
				continue;
			}
			$nullable = (new \ReflectionProperty($class, $property))->getType()?->allowsNull() ?? true;
			$value = $values[$column] ?? ($nullable ? null : match ($type) {
				'integer' => 7,
				'boolean' => false,
				default => preg_match('/(date|_on|_from|_to|_end|deadline)$/', $column) === 1 ? '2026-12-01' : 'x',
			});
			$qb->setValue($column, $qb->createNamedParameter($value, match (true) {
				$value === null => IQueryBuilder::PARAM_NULL,
				$type === 'integer' => IQueryBuilder::PARAM_INT,
				$type === 'boolean' => IQueryBuilder::PARAM_BOOL,
				default => IQueryBuilder::PARAM_STR,
			}));
		}
		$qb->executeStatement();
		return $qb->getLastInsertId();
	}

	/** @return array<string, array<string, int>> table => rows and the sum of every plain integer column */
	private function totals(int $companyId): array {
		$db = Server::get(IDBConnection::class);
		$totals = [];
		foreach (BackupTables::TABLES as $table => $class) {
			$skip = [...BackupTables::NOT_REFERENCES, ...array_keys(BackupTables::REFERENCES[$table] ?? []), 'created_at', 'updated_at', 'running_since'];
			$entity = new $class();
			$columns = [];
			foreach ($entity->getFieldTypes() as $property => $type) {
				$column = $entity->propertyToColumn($property);
				if ($type === 'integer' && !in_array($column, $skip, true)) {
					$columns[] = $column;
				}
			}
			$qb = $db->getQueryBuilder();
			$result = $qb->select('*')->from($table)
				->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($companyId)))->executeQuery();
			$totals[$table] = ['rows' => 0] + array_fill_keys($columns, 0);
			while (($row = $result->fetch()) !== false) {
				$totals[$table]['rows']++;
				foreach ($columns as $column) {
					$totals[$table][$column] += (int)$row[$column];
				}
			}
			$result->closeCursor();
		}
		return $totals;
	}

	public function testLeftoversOfDeletedRecordsDoNotStopTheRestore(): void {
		$invoice = $this->finalizedInvoice();
		Server::get(PaymentService::class)->record($this->companyId, $invoice->getId(), 5000, '2026-12-10', 'transfer', 'Teilzahlung', null, self::USER);
		// One row per table, all of its references point to nothing
		$required = 0;
		foreach (BackupTables::REFERENCES as $table => $references) {
			$this->rawRow($table, ['company_id' => $this->companyId] + array_map(static fn () => 999999999, $references));
			$required += count(array_filter(array_keys($references), static fn (string $c) => BackupTables::isRequired($table, $c)));
		}
		// The same item seen by two deleted sources: must not collide
		$this->rawRow('faktura_inbox_items', ['company_id' => $this->companyId, 'source_id' => 999999998]);
		$required++;
		$before = $this->totals($this->companyId);
		$zip = $this->backup();

		$check = BackupVerifier::verify($zip);
		self::assertTrue($check['ok']);
		$reported = 0;
		foreach ($check['warnings'] as $warning) {
			if (str_starts_with($warning, 'Left over from deleted records')) {
				preg_match_all('/\((\d+)\)/', $warning, $m);
				$reported += (int)array_sum($m[1]);
			}
		}
		self::assertSame($required, $reported, implode("\n", $check['warnings']));

		// A part payment without its expense is left out: the reports could not be opened
		self::assertSame(1, $before['faktura_expense_parts']['rows']);
		$before['faktura_expense_parts'] = array_map(static fn () => 0, $before['faktura_expense_parts']);

		// Twice, as the leftovers of both copies end up in the same tables
		foreach ([1, 2] as $_) {
			$result = $this->restore($zip, self::OTHER);
			self::assertContains('Some records point to entries that were deleted before the backup was made. They were restored without that link', $result['warnings']);
			$after = $this->totals($result['companyId']);
			// The restore writes one audit entry
			self::assertSame($before['faktura_audit_log']['rows'] + 1, $after['faktura_audit_log']['rows']);
			unset($after['faktura_audit_log'], $before['faktura_audit_log']);
			self::assertSame($before, $after);
			Server::get(ExpenseParts::class)->countingIn($result['companyId'], 2026);
			$before['faktura_audit_log'] = ['rows' => $this->totals($this->companyId)['faktura_audit_log']['rows']];
			self::assertNull(Server::get(AuditLogService::class)->verify($result['companyId']));
		}
	}

	public function testNothingRunsOrReadsInTheNameOfUsersFromTheZip(): void {
		$companies = Server::get(CompanyMapper::class);
		$company = $companies->find($this->companyId);
		$company->setDunningSettings(json_encode(['levels' => [], 'interestRate' => '5', 'auto' => ['mode' => 'send', 'maxLevel' => 2, 'hour' => 8, 'runAs' => self::USER]]));
		$companies->update($company);
		$acting = ['faktura_inbox_sources' => 'user_id', 'faktura_bank_connections' => 'user_id', 'faktura_recurring' => 'run_as', 'faktura_fixed_costs' => 'run_as',
			// The draft of a deleted fixed cost is booked in the name of its creator
			'faktura_expenses' => 'created_by'];
		foreach ($acting as $table => $column) {
			$this->rawRow($table, ['company_id' => $this->companyId, $column => self::USER] + ($table === 'faktura_expenses' ? ['status' => 'draft'] : []));
		}
		$zip = $this->backup();
		$check = Server::get(BackupRestorer::class)->inspect($zip, self::OTHER);
		self::assertSame([self::USER], $check['otherMembers']);
		self::assertTrue($check['reminders']);

		$result = Server::get(BackupRestorer::class)->restore($zip, self::OTHER, hash_file('sha256', $zip));
		$this->restored[] = $newId = $result['companyId'];
		self::assertSame([self::USER], $result['otherMembers']);
		self::assertTrue($result['paused']['reminders']);
		self::assertSame([self::OTHER], array_map(static fn ($m) => $m->getUserId(), Server::get(CompanyUserMapper::class)->findByCompany($newId)));
		$auto = DunningService::settingsOf($companies->find($newId))['auto'];
		self::assertSame(['mode' => 'off', 'maxLevel' => 2, 'hour' => 8, 'runAs' => null], $auto);
		$db = Server::get(IDBConnection::class);
		foreach ($acting as $table => $column) {
			$qb = $db->getQueryBuilder();
			$users = $qb->select($column)->from($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($newId)))->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
			self::assertSame([self::OTHER], $users, $table);
		}
	}

	public function testBookedExpensesKeepTheirCreator(): void {
		$this->rawRow('faktura_expenses', ['company_id' => $this->companyId, 'status' => 'booked', 'created_by' => self::USER]);
		$newId = $this->restore($this->backup(), self::OTHER)['companyId'];
		self::assertSame([self::USER], array_map(static fn ($e) => $e->getCreatedBy(), Server::get(ExpenseMapper::class)->findAllInCompany($newId)));
	}

	/** A column left out of the ZIP gets the default of the database: status "draft", and active. */
	public function testColumnsLeftOutOfTheZipSwitchNothingOn(): void {
		$left = ['faktura_expenses' => 'status', 'faktura_recurring' => 'active', 'faktura_fixed_costs' => 'active'];
		$this->rawRow('faktura_expenses', ['company_id' => $this->companyId, 'status' => 'booked', 'created_by' => self::USER]);
		$this->rawRow('faktura_recurring', ['company_id' => $this->companyId, 'active' => true]);
		$this->rawRow('faktura_fixed_costs', ['company_id' => $this->companyId, 'active' => true]);
		$path = $this->backup();
		$zip = new ZipArchive();
		$zip->open($path);
		$manifest = json_decode($zip->getFromName('manifest.json'), true);
		foreach ($left as $table => $column) {
			$name = $manifest['tables'][$table]['json'];
			$json = json_encode(array_map(static fn (array $r): array => array_diff_key($r, [$column => 0]), json_decode($zip->getFromName($name), true)));
			$zip->addFromString($name, $json);
			$manifest['sha256'][$name] = hash('sha256', $json);
		}
		$zip->addFromString('manifest.json', json_encode($manifest));
		$zip->close();

		self::assertSame(2, Server::get(BackupRestorer::class)->inspect($path, self::OTHER)['recurring']);
		$result = $this->restore($path, self::OTHER);
		self::assertSame(2, $result['paused']['recurring']);
		$expenses = Server::get(ExpenseMapper::class)->findAllInCompany($result['companyId']);
		self::assertSame([['draft', self::OTHER]], array_map(static fn ($e) => [$e->getStatus(), $e->getCreatedBy()], $expenses));
		foreach (['faktura_recurring', 'faktura_fixed_costs'] as $table) {
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$active = $qb->select('active')->from($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($result['companyId'])))->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
			self::assertSame([false], array_map(static fn ($a): bool => (bool)$a, $active), $table);
		}
	}

	/** Whoever restores a backup must not learn which accounts this Nextcloud has; administrators may. */
	public function testOnlyTheCommandTellsWhichMembersExist(): void {
		foreach ([self::OTHER, 'faktura-nobody'] as $user) {
			$this->rawRow('faktura_company_users', ['company_id' => $this->companyId, 'user_id' => $user, 'role' => 'viewer']);
		}
		$zip = $this->backup();
		$check = Server::get(BackupRestorer::class)->inspect($zip, self::USER);
		self::assertEqualsCanonicalizing([self::OTHER, 'faktura-nobody'], $check['otherMembers']);
		unset($check['otherMembers'], $check['company'], $check['folder']);
		self::assertStringNotContainsString('faktura-', (string)json_encode($check));

		$output = new BufferedOutput();
		self::assertSame(0, Server::get(BackupRestore::class)->run(new ArrayInput(['file' => $zip, 'user' => self::USER, '--dry-run' => true]), $output));
		$text = $output->fetch();
		self::assertStringContainsString('with their role from the backup: ' . self::OTHER . "\n", $text);
		self::assertStringContainsString('(left out): faktura-nobody' . "\n", $text);
	}

	/** An administrator restores the company as it was. */
	public function testAdministratorRestoreKeepsTheMembers(): void {
		$this->rawRow('faktura_inbox_sources', ['company_id' => $this->companyId, 'user_id' => self::USER]);
		$zip = $this->backup();
		$result = Server::get(BackupRestorer::class)->restore($zip, self::OTHER, hash_file('sha256', $zip), true);
		$this->restored[] = $result['companyId'];
		$users = array_map(static fn ($m) => $m->getUserId(), Server::get(CompanyUserMapper::class)->findByCompany($result['companyId']));
		self::assertEqualsCanonicalizing([self::USER, self::OTHER], $users);
		// A folder source reads the files of its user
		self::assertSame(self::OTHER, Server::get(InboxSourceMapper::class)->findAllInCompany($result['companyId'])[0]->getUserId());
	}

	public function testNumberRangesContinueAfterTheHighestUsedNumber(): void {
		$invoice = $this->finalizedInvoice();
		// As in a backup written while an invoice was being finalized
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_number_ranges')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))
			->andWhere($qb->expr()->eq('document_type', $qb->createNamedParameter('invoice')))
			->andWhere($qb->expr()->neq('year', $qb->createNamedParameter(0)))->executeStatement();
		$result = $this->restore($this->backup(), self::OTHER);
		self::assertContains('Number ranges were moved on to the next free number', $result['warnings']);
		$newId = $result['companyId'];
		$new = Server::get(DocumentMapper::class)->findAllInCompany($newId)[0];
		self::assertSame($invoice->getNumber(), $new->getNumber());
		$numbers = Server::get(NumberRangeService::class);
		$date = new \DateTimeImmutable('2026-12-20');
		$numbers->prepare($newId, 'invoice', $date);
		$db->beginTransaction();
		self::assertSame('RE-2026-0002', $numbers->next($newId, 'invoice', $date));
		$db->rollBack();
	}

	/** @return array<string, array{list<array{string, int}>, int, string, string}> */
	public static function numberPatterns(): array {
		return [
			'month dropped' => [[['{YY}{MM}{NNN}', 3], ['{YY}{NNNN}', 1]], 0, '260005', '270001'],
			'year dropped' => [[['R{YYYY}{NN}', 3], ['R{NNNNN}', 1]], 0, 'R00002', 'R00003'],
			'counter behind' => [[['RE-{YYYY}-{NNNN}', 3]], 2, 'RE-2026-0004', 'RE-2027-0001'],
			'counter behind after a change' => [[['{YY}{MM}{NNN}', 3], ['{YY}{NNNN}', 3]], 2, '260007', '270001'],
			'counter behind without a year' => [[['R{YYYY}{NN}', 2], ['R{NNNNN}', 3]], 3, 'R00004', 'R00005'],
		];
	}

	/**
	 * @param list<array{string, int}> $patterns one after the other, with the numbers assigned
	 * @param int $behind how far the counter in the backup is behind
	 */
	#[DataProvider('numberPatterns')]
	public function testCountersNeitherJumpNorRepeat(array $patterns, int $behind, string $next, string $nextYear): void {
		$numbers = Server::get(NumberRangeService::class);
		$db = Server::get(IDBConnection::class);
		$assign = static function (int $companyId, string $date) use ($numbers, $db): string {
			$date = new \DateTimeImmutable($date);
			$numbers->prepare($companyId, 'invoice', $date);
			$db->beginTransaction();
			$number = $numbers->next($companyId, 'invoice', $date);
			$db->commit();
			return $number;
		};
		foreach ($patterns as [$pattern, $count]) {
			$numbers->setPattern($this->companyId, 'invoice', $pattern);
			for ($i = 0; $i < $count; $i++) {
				$this->rawRow('faktura_documents', ['company_id' => $this->companyId, 'type' => 'invoice', 'status' => 'finalized', 'number' => $assign($this->companyId, '2026-12-20')]);
			}
		}
		if ($behind > 0) {
			$ranges = Server::get(NumberRangeMapper::class);
			$range = $ranges->findRange($this->companyId, 'invoice', $numbers->restartsYearly($this->companyId, 'invoice') ? 2026 : 0);
			$range->setNextValue($range->getNextValue() - $behind);
			$ranges->update($range);
		}
		$result = $this->restore($this->backup(), self::OTHER);
		self::assertSame($behind > 0, in_array('Number ranges were moved on to the next free number', $result['warnings'], true));
		self::assertSame([$next, $nextYear], [$assign($result['companyId'], '2026-12-21'), $assign($result['companyId'], '2027-01-02')]);
	}

	/** An invoice finalized while the tables are read is in the backup completely or not at all. */
	public function testBackupIsOneSnapshot(): void {
		$first = $this->finalizedInvoice();
		$draft = Server::get(DocumentService::class)->derive(self::USER, $this->companyId, $first->getId(), 'credit_note');
		$temp = $this->createMock(ITempManager::class);
		$calls = 0;
		// ZIP, then two files per table: this is the JSON of the table read just before the documents
		$at = 2 * array_search('faktura_documents', array_keys(BackupTables::TABLES), true);
		$temp->method('getTemporaryFile')->willReturnCallback(function (string $suffix = '') use (&$calls, $at, $draft): string {
			if (++$calls === $at) {
				$proc = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/finalize.php', (string)$this->companyId, (string)$draft->getId()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
				$out = stream_get_contents($pipes[1]);
				$err = stream_get_contents($pipes[2]);
				self::assertSame(0, proc_close($proc), $err);
				self::assertSame('RK-' . LocalClock::date('Y') . '-0001', $out);
			}
			return Server::get(ITempManager::class)->getTemporaryFile($suffix);
		});
		// Every look at the clock is half a minute later, so each renew() of the lock writes to the
		// database. SQLite refuses that ("database is locked") in a snapshot older than the invoice.
		$time = $this->createMock(ITimeFactory::class);
		$now = time();
		$time->method('getTime')->willReturnCallback(static function () use (&$now): int {
			return $now += 30;
		});
		$locks = new LockService(Server::get(IDBConnection::class), $time);
		$lock = 'backup-test-' . bin2hex(random_bytes(4));
		self::assertTrue($locks->acquire($lock, 900));
		$writer = new BackupWriter(...array_map(
			static fn (\ReflectionParameter $p) => match ($name = $p->getType()->getName()) {
				ITempManager::class => $temp,
				LockService::class => $locks,
				default => Server::get($name),
			},
			(new \ReflectionMethod(BackupWriter::class, '__construct'))->getParameters(),
		));
		$start = $now;
		$zip = new ZipArchive();
		$zip->open($writer->write($this->companyId, self::USER)['path']);
		$numbers = array_column(json_decode($zip->getFromName('data/documents.json'), true), 'number');
		$entities = array_column(json_decode($zip->getFromName('data/audit_log.json'), true), 'action');
		$zip->close();
		self::assertGreaterThan($start + 30 * count(BackupTables::TABLES), $now, 'extended for every table');
		$locks->release($lock);
		self::assertSame([$first->getNumber(), null], $numbers);
		self::assertCount(1, array_keys($entities, 'finalize', true));
		self::assertFalse(Server::get(IDBConnection::class)->inTransaction());
	}
}
