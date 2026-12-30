<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupRestorer;
use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Backup\BackupWriter;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Export\EbInterface\EbInterfaceExporter;
use OCA\Faktura\Export\Ubl\UblExporter;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentPreviewService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\DocumentSettingsService;
use OCA\Faktura\Service\ExternalInvoices;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\VatReturnService;
use OCA\Faktura\Tests\Integration\LocalClock;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Invoices that were issued with another program. */
final class ExternalInvoicesTest extends TestCase {
	private const USER = 'faktura-external-test';
	private const PDF = "%PDF-1.4\nthe invoice the customer received\n%%EOF";

	private DocumentService $documents;
	private ExternalInvoices $external;
	private int $companyId = 0;
	private int $customerId = 0;
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->documents = Server::get(DocumentService::class);
		$this->external = Server::get(ExternalInvoices::class);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ($this->companyIds as $id) {
			foreach (array_keys(BackupTables::TABLES) as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
		}
		foreach (Server::get(IRootFolder::class)->getUserFolder(self::USER)->getDirectoryListing() as $node) {
			if (str_starts_with($node->getName(), 'Faktura')) {
				$node->delete();
			}
		}
	}

	private function setUpCompany(string $country = 'AT', array $more = []): void {
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, $more + ($country === 'AT'
			? ['name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'iban' => 'AT611904300234573201']
			: ['name' => 'Muster IT', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin', 'iban' => 'DE89370400440532013000']))->getId();
		$this->companyIds[] = $this->companyId;
		$this->customerId = Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => $country, 'street' => 'Ring 5', 'city' => 'Linz', 'postalCode' => '4020',
		])->getId();
	}

	private function input(array $more = []): array {
		return $more + [
			'type' => 'invoice', 'customerId' => $this->customerId, 'external' => true, 'externalNumber' => 'ALT-77',
			'issueDate' => LocalClock::date('Y-m-d'),
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard']],
		];
	}

	private function draft(array $more = [], bool $pdf = true): int {
		$id = $this->documents->create(self::USER, $this->companyId, $this->input($more))->getId();
		if ($pdf) {
			$this->external->upload(self::USER, $this->companyId, $id, 'Rechnung alt.pdf', self::PDF, null);
		}
		return $id;
	}

	private function finalized(array $more = []): Document {
		return $this->documents->finalize(self::USER, $this->companyId, $this->draft($more));
	}

	private function own(string $type = 'invoice', array $more = []): Document {
		return $this->finalize($this->documents->create(self::USER, $this->companyId, ['type' => $type, 'external' => false] + $this->input($more))->getId());
	}

	private function finalize(int $id): Document {
		return $this->documents->finalize(self::USER, $this->companyId, $id);
	}

	private function load(int $id): Document {
		return Server::get(DocumentMapper::class)->findInCompany($this->companyId, $id);
	}

	/** @return list<string> */
	private function files(string $folder): array {
		$node = Server::get(IRootFolder::class)->getUserFolder(self::USER)->get('Faktura/Rechnungen/' . $folder);
		self::assertInstanceOf(Folder::class, $node);
		$names = array_map(static fn ($n): string => $n->getName(), $node->getDirectoryListing());
		sort($names);
		return $names;
	}

	private function file(?int $id): File {
		$file = Server::get(IRootFolder::class)->getUserFolder(self::USER)->getFirstNodeById((int)$id);
		self::assertInstanceOf(File::class, $file);
		return $file;
	}

	private function assertRefused(string $reason, callable $call): FinalizationException {
		try {
			$call();
		} catch (FinalizationException $e) {
			self::assertSame($reason, $e->reason);
			return $e;
		}
		self::fail('Expected to be refused: ' . $reason);
	}

	#[DataProvider('countries')]
	public function testKeepsItsNumberAndItsPdf(string $country): void {
		$this->setUpCompany($country);
		$id = $this->draft();
		self::assertNull($this->load($id)->getNumber());
		self::assertSame(['Rechnung alt.pdf'], $this->files('Entwürfe'));

		$document = $this->finalize($id);
		self::assertSame('ALT-77', $document->getNumber());
		$files = Server::get(DocumentExportService::class)->exportUnchanged($this->companyId, $id, self::USER);
		self::assertNull($files['xml']);
		self::assertSame('ALT-77.pdf', $files['pdf']->getName());
		self::assertSame(self::PDF, $files['pdf']->getContent());
		self::assertSame(['ALT-77.pdf'], $this->files(LocalClock::date('Y')));
		self::assertSame([], $this->files('Entwürfe'));
		$stored = $this->load($id);
		self::assertSame([$files['pdf']->getId(), null, null], [$stored->getPdfFileId(), $stored->getXmlFileId(), $stored->getExternalFileId()]);
		self::assertSame(self::PDF, Server::get(DocumentPreviewService::class)->pdf(self::USER, $this->companyId, $id)['pdf']);
		self::assertNull(Server::get(AuditLogService::class)->verify($this->companyId));

		// The own numbers start as if nothing had happened
		self::assertStringEndsWith('0001', (string)$this->own()->getNumber());
	}

	public static function countries(): array {
		return ['Austria' => ['AT'], 'Germany' => ['DE']];
	}

	public function testOwnNumbersSkipOneThatWasTypedIn(): void {
		$this->setUpCompany();
		$year = LocalClock::date('Y');
		$this->finalized(['externalNumber' => "RE-$year-0002"]);
		self::assertSame(["RE-$year-0001", "RE-$year-0003"], [$this->own()->getNumber(), $this->own()->getNumber()]);
	}

	public function testSettingsCanStillBeSavedWhenTheNextNumberWasTypedIn(): void {
		$this->setUpCompany();
		$year = LocalClock::date('Y');
		$this->finalized(['externalNumber' => "RE-$year-0001"]);
		$save = fn (?int $next): array => Server::get(DocumentSettingsService::class)->update(self::USER, $this->companyId,
			['numberRanges' => [['type' => 'invoice', 'pattern' => 'RE-{YYYY}-{NNNN}', 'next' => $next]]]);
		$save(null);
		$save(1);
		self::assertSame("RE-$year-0002", $this->own()->getNumber());
	}

	public function testNumberDateAndPdfAreRequired(): void {
		$this->setUpCompany();
		$id = $this->draft(['externalNumber' => '', 'issueDate' => null], false);
		$e = $this->assertRefused('missing_data', fn () => $this->finalize($id));
		self::assertSame(['document.external_number', 'document.issue_date', 'document.external_file'], $e->fields);
		self::assertSame('draft', $this->load($id)->getStatus());
	}

	public function testANumberIsUsedOnce(): void {
		$this->setUpCompany();
		$own = $this->own();
		$this->finalized();
		foreach (['ALT-77', (string)$own->getNumber()] as $number) {
			$id = $this->draft(['externalNumber' => $number]);
			$this->assertRefused('number_used', fn () => $this->finalize($id));
		}
	}

	public function testChangedOrDeletedOriginalIsNoticed(): void {
		$this->setUpCompany();
		$id = $this->draft();
		$file = $this->file($this->load($id)->getExternalFileId());
		$file->putContent('%PDF-1.4 something else');
		$this->assertRefused('file_changed', fn () => $this->finalize($id));
		$file->delete();
		Server::get(\OCP\Files\Config\IUserMountCache::class)->clear();
		$this->assertRefused('original_missing', fn () => $this->finalize($id));
		// Chosen again
		$this->external->upload(self::USER, $this->companyId, $id, 'neu.pdf', self::PDF, null);
		self::assertSame('ALT-77', $this->finalize($id)->getNumber());
	}

	public function testOnlyPdfsOfDraftInvoicesAreTaken(): void {
		$this->setUpCompany();
		$id = $this->draft(pdf: false);
		foreach (['', '<html>'] as $content) {
			try {
				$this->external->upload(self::USER, $this->companyId, $id, 'x.pdf', $content, null);
				self::fail('Accepted: ' . $content);
			} catch (ValidationException $e) {
				self::assertArrayHasKey('file', $e->errors);
			}
		}
		$this->assertRefused('changed', fn () => $this->external->upload(self::USER, $this->companyId, $id, 'x.pdf', self::PDF, 'old'));
		$quote = $this->documents->create(self::USER, $this->companyId, ['type' => 'quote'] + $this->input())->getId();
		$this->assertRefused('type', fn () => $this->external->upload(self::USER, $this->companyId, $quote, 'x.pdf', self::PDF, null));
		$final = $this->finalized();
		$this->assertRefused('immutable', fn () => $this->external->upload(self::USER, $this->companyId, $final->getId(), 'x.pdf', self::PDF, null));
		$this->assertRefused('immutable', fn () => $this->external->remove(self::USER, $this->companyId, $final->getId(), null));
		$this->expectException(ForbiddenException::class);
		$this->external->upload('somebody-else', $this->companyId, $id, 'x.pdf', self::PDF, null);
	}

	public function testUploadsLeaveNothingBehind(): void {
		$this->setUpCompany();
		$id = $this->draft();
		$this->external->upload(self::USER, $this->companyId, $id, '../../b:ild.PDF', self::PDF, null);
		self::assertSame(['b_ild.pdf'], $this->files('Entwürfe'));
		$this->external->remove(self::USER, $this->companyId, $id, null);
		self::assertSame([], $this->files('Entwürfe'));

		$deleted = $this->draft();
		$this->documents->delete(self::USER, $this->companyId, $deleted);
		self::assertSame([], $this->files('Entwürfe'));

		// Decided otherwise after the upload: an invoice of Faktura
		$own = $this->draft();
		$this->documents->update(self::USER, $this->companyId, $own, $this->input(['external' => false]));
		$document = $this->finalize($own);
		self::assertStringStartsWith('RE-', (string)$document->getNumber());
		self::assertSame([null, null], [$document->getExternalNumber(), $document->getExternalFileId()]);
		self::assertSame([], $this->files('Entwürfe'));
	}

	/** Such as the assistants, which do not know the field */
	public function testUpdateWithoutTheFieldKeepsIt(): void {
		$this->setUpCompany();
		$id = $this->draft();
		$input = $this->input(['title' => 'Neu']);
		unset($input['external'], $input['externalNumber']);
		$document = $this->documents->update(self::USER, $this->companyId, $id, $input);
		self::assertSame([true, 'ALT-77'], [$document->getExternal(), $document->getExternalNumber()]);
	}

	public function testThereIsNoEInvoice(): void {
		$this->setUpCompany();
		$document = $this->finalized();
		foreach ([UblExporter::class, EbInterfaceExporter::class] as $exporter) {
			try {
				Server::get($exporter)->export($this->companyId, $document->getId());
				self::fail($exporter);
			} catch (EInvoiceException $e) {
				self::assertSame('external', $e->reason);
			}
		}
	}

	/** The original was right when it was issued, Faktura cannot demand more for it */
	public function testMissingDetailsForAnEInvoiceDoNotMatter(): void {
		$this->setUpCompany('DE', ['email' => '', 'phone' => '']);
		$this->customerId = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Stadt Linz', 'kind' => 'public', 'countryCode' => 'DE'])->getId();
		self::assertSame('ALT-77', $this->finalized()->getNumber());
	}

	public function testCorrectionIsADocumentOfFaktura(): void {
		$this->setUpCompany();
		$invoice = $this->finalized();
		$credit = $this->finalize($this->documents->derive(self::USER, $this->companyId, $invoice->getId(), 'credit_note')->getId());
		self::assertFalse((bool)$credit->getExternal());
		self::assertNotSame('ALT-77', $credit->getNumber());
		$files = Server::get(DocumentExportService::class)->export($this->companyId, $credit->getId(), self::USER);
		self::assertStringContainsString('ALT-77', (string)$files['xml']?->getContent());
		self::assertSame('ALT-77', $this->load($invoice->getId())->getNumber());

		$copy = $this->documents->copy(self::USER, $this->companyId, $invoice->getId());
		self::assertFalse((bool)$copy->getExternal());
		self::assertNull($copy->getExternalFileId());
	}

	#[DataProvider('vatFields')]
	public function testTurnoverCountsInTheMonthOfTheInvoice(string $country, string $field, int $tax): void {
		$this->setUpCompany($country);
		$date = LocalClock::date('Y-m-d', 'first day of last month');
		$id = $this->draft(['issueDate' => $date, 'serviceDateFrom' => $date]);
		$notes = $this->external->notes($this->load($id));
		self::assertSame([substr($date, 0, 7), false], [$notes['vatMonth'], $notes['vatWhenPaid']]);
		$this->finalize($id);
		$of = function (string $day) use ($field): array {
			$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($day, 0, 4), substr($day, 5, 2));
			$f = array_column($r['fields'], null, 'key')[$field] ?? null;
			return [$f['base'] ?? 0, $f['tax'] ?? 0];
		};
		self::assertSame([100000, $tax], $of($date));
		self::assertSame([0, 0], $of(LocalClock::date('Y-m-d')));
	}

	#[DataProvider('vatFields')]
	public function testWithCashBasisTheVatCountsWhenItIsPaid(string $country, string $field, int $tax): void {
		$this->setUpCompany($country);
		$mapper = Server::get(CompanyMapper::class);
		$company = $mapper->find($this->companyId);
		$company->setVatCashBasis(true);
		$mapper->update($company);
		$date = LocalClock::date('Y-m-d', 'first day of last month');
		$id = $this->draft(['issueDate' => $date, 'serviceDateFrom' => $date]);
		self::assertTrue($this->external->notes($this->load($id))['vatWhenPaid']);
		$document = $this->finalize($id);
		$today = LocalClock::date('Y-m-d');
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $id, ['amount' => (string)($document->getGrossTotal() / 100), 'paidOn' => $today]);
		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($today, 0, 4), substr($today, 5, 2));
		$f = array_column($r['fields'], null, 'key')[$field];
		self::assertSame([100000, $tax], [$f['base'], $f['tax']]);
	}

	public static function vatFields(): array {
		return ['Austria' => ['AT', '022', 20000], 'Germany' => ['DE', '81', 19000]];
	}

	public function testNotes(): void {
		$this->setUpCompany();
		$year = LocalClock::date('Y');
		$notes = fn (string $number): ?string => $this->external->notes($this->load($this->draft(['externalNumber' => $number], false)))['nextNumber'];
		self::assertNull($notes('ALT-77'));
		self::assertNull($notes('RE-' . ((int)$year - 1) . '-0150'), 'own numbers start again this year');
		self::assertSame("RE-$year-0001", $notes("RE-$year-0150"));
		self::assertNull($this->external->notes($this->load($this->draft()))['vatMonth'], 'this month');
		$this->own();
		self::assertNull($notes("RE-$year-0150"), 'the counter can no longer be set');
	}

	#[DataProvider('accounting')]
	public function testAccountingExportHasTheOldNumber(string $country, string $format): void {
		$this->setUpCompany($country);
		$this->finalized();
		$service = Server::get(AccountingExportService::class);
		if ($format === 'datev') {
			$service->updateSettings(self::USER, $this->companyId, ['chart' => 'SKR04', 'consultantNumber' => '1234567', 'clientNumber' => '815', 'accountLength' => '4', 'fiscalYearStartMonth' => '1']);
		}
		self::assertStringContainsString('ALT-77', $service->export(self::USER, $this->companyId, $format, (int)LocalClock::date('Y'), 'year')['content']);
	}

	public static function accounting(): array {
		return ['RZL' => ['AT', 'rzl'], 'DATEV' => ['DE', 'datev']];
	}

	public function testOverdueOnesAreNotRemindedByThemselves(): void {
		$this->setUpCompany();
		$old = $this->finalized(['issueDate' => LocalClock::date('Y-m-d', '-90 days'), 'dueDate' => LocalClock::date('Y-m-d', '-60 days')]);
		self::assertTrue((bool)$this->load($old->getId())->getDunningBlocked());
		$new = $this->finalized(['externalNumber' => 'ALT-78', 'dueDate' => LocalClock::date('Y-m-d', '+14 days')]);
		self::assertFalse((bool)$this->load($new->getId())->getDunningBlocked());
	}

	public function testBackupBringsOriginalsAlong(): void {
		$this->setUpCompany();
		$year = LocalClock::date('Y');
		$final = $this->finalized(['externalNumber' => "RE-$year-0500"]);
		Server::get(DocumentExportService::class)->export($this->companyId, $final->getId(), self::USER);
		$this->draft();
		$zip = Server::get(BackupWriter::class)->write($this->companyId, self::USER)['path'];
		try {
			$this->companyId = Server::get(BackupRestorer::class)->restore($zip, self::USER, (string)hash_file('sha256', $zip))['companyId'];
			$this->companyIds[] = $this->companyId;
		} finally {
			@unlink($zip);
		}
		$byStatus = [];
		foreach (Server::get(DocumentMapper::class)->findAllInCompany($this->companyId) as $d) {
			$byStatus[$d->getStatus()] = $d;
			$this->customerId = (int)$d->getCustomerId();
		}
		self::assertSame(self::PDF, $this->file($byStatus['final']->getPdfFileId())->getContent());
		self::assertSame('ALT-77', $this->finalize($byStatus['draft']->getId())->getNumber());
		self::assertSame("RE-$year-0001", $this->own()->getNumber(), 'the typed number does not move the own ones');
	}
}
