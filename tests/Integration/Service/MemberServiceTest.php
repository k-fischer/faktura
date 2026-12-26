<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupWriter;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Notification\Notifier;
use OCA\Faktura\Service\AuditAnchorService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\MemberService;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class MemberServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents',
		'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const OWNER = 'faktura-member-owner';
	private const OTHER = 'faktura-member-other';

	private MemberService $members;
	private int $companyId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::OWNER, self::OTHER] as $uid) {
			if (!$users->userExists($uid)) {
				$users->createUser($uid, 'Test-Password-' . bin2hex(random_bytes(8)));
			}
		}
		$this->members = Server::get(MemberService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::OWNER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		foreach ([self::OWNER, self::OTHER] as $uid) {
			$folder = Server::get(IRootFolder::class)->getUserFolder($uid);
			if ($folder->nodeExists('Faktura')) {
				$folder->get('Faktura')->delete();
			}
		}
	}

	public function testAddChangeAndRemoveMembers(): void {
		$list = $this->members->add(self::OWNER, $this->companyId, self::OTHER, 'member');
		self::assertSame([self::OWNER, self::OTHER], array_column($list, 'userId'));
		self::assertTrue($list[0]['archive']);

		// Members work with documents but cannot manage members
		Server::get(CompanyService::class)->get(self::OTHER, $this->companyId);
		try {
			$this->members->add(self::OTHER, $this->companyId, 'admin', 'member');
			self::fail('Member could add members');
		} catch (ForbiddenException) {
		}

		try {
			$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'member');
			self::fail('Added twice');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('userId', $e->errors);
		}

		$this->members->setRole(self::OWNER, $this->companyId, self::OTHER, 'owner');
		$this->members->setRole(self::OTHER, $this->companyId, self::OTHER, 'member');
		$this->members->remove(self::OTHER, $this->companyId, self::OTHER);
		self::assertCount(1, $this->members->list(self::OWNER, $this->companyId));
		$this->expectException(ForbiddenException::class);
		Server::get(CompanyService::class)->get(self::OTHER, $this->companyId);
	}

	public function testViewerCanReadButNotWrite(): void {
		$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'viewer');
		$customers = Server::get(CustomerService::class);
		$customer = $customers->create(self::OWNER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => 'AT']);
		self::assertCount(1, $customers->search(self::OTHER, $this->companyId));
		self::assertCount(0, Server::get(DocumentService::class)->search(self::OTHER, $this->companyId));
		$this->expectException(ForbiddenException::class);
		$customers->update(self::OTHER, $this->companyId, $customer->getId(), ['name' => 'Geändert', 'countryCode' => 'AT']);
	}

	public function testLastOwnerAndArchiveUserStay(): void {
		try {
			$this->members->remove(self::OWNER, $this->companyId, self::OWNER);
			self::fail('Last owner removed');
		} catch (FinalizationException) {
		}
		$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'owner');
		try {
			$this->members->setRole(self::OTHER, $this->companyId, self::OWNER, 'member');
			self::fail('Archive user demoted');
		} catch (FinalizationException $e) {
			self::assertSame('archive', $e->reason);
			self::assertStringContainsString('has to take it over', $e->getMessage());
		}
		$list = $this->members->setArchiveUser(self::OTHER, $this->companyId, self::OTHER);
		self::assertSame([false, true], array_column($list, 'archive'));
		$this->members->remove(self::OTHER, $this->companyId, self::OWNER);
		self::assertSame([self::OTHER], array_column($this->members->list(self::OTHER, $this->companyId), 'userId'));
	}

	public function testExportsOfMembersGoToTheArchiveUser(): void {
		$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'member');
		$customerId = Server::get(CustomerService::class)->create(self::OTHER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020',
		])->getId();
		$documents = Server::get(DocumentService::class);
		$draft = $documents->create(self::OTHER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customerId,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		]);
		$invoice = $documents->finalize(self::OTHER, $this->companyId, $draft->getId());
		$files = Server::get(DocumentExportService::class)->export($this->companyId, $invoice->getId(), self::OTHER);
		$root = Server::get(IRootFolder::class);
		self::assertNotNull($root->getUserFolder(self::OWNER)->getFirstNodeById($files['pdf']->getId()));
		self::assertFalse($root->getUserFolder(self::OTHER)->nodeExists('Faktura'));
		// Exporting again as the owner finds the same files
		self::assertSame($files['pdf']->getId(), Server::get(DocumentExportService::class)->export($this->companyId, $invoice->getId(), self::OWNER)['pdf']->getId());
	}

	/** Nobody gets the files of a company put into their account by someone else. */
	public function testArchiveCanOnlyBeTakenOverByOneself(): void {
		$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'owner');
		$this->expectException(ForbiddenException::class);
		$this->members->setArchiveUser(self::OWNER, $this->companyId, self::OTHER);
	}

	public function testDeletedArchiveHolderIsReportedAndCanBeReplaced(): void {
		Server::get(IAppManager::class)->loadApp('notifications');
		$gone = 'faktura-member-gone';
		$users = Server::get(IUserManager::class);
		$user = $users->get($gone) ?: $users->createUser($gone, 'Test-Password-' . bin2hex(random_bytes(8)));
		$this->members->add(self::OWNER, $this->companyId, $gone, 'owner');
		$this->members->setArchiveUser($gone, $this->companyId, $gone);
		$companies = Server::get(CompanyMapper::class);
		self::assertSame([$gone], $this->members->responsibleUsers($companies->find($this->companyId)));
		$user->delete();

		$manager = Server::get(INotificationManager::class);
		$told = $manager->createNotification();
		$told->setApp('faktura')->setUser(self::OWNER)->setObject('company', (string)$this->companyId)->setSubject('archive_user_deleted');
		self::assertSame(1, $manager->getCount($told));
		$text = Server::get(Notifier::class)->prepare($told->setSubject('archive_user_deleted', ['company' => 'Muster', 'user' => $gone, 'owner' => true, 'id' => 1]), 'en');
		self::assertStringContainsString($gone, $text->getParsedSubject());
		$told = $manager->createNotification();
		$told->setApp('faktura')->setUser(self::OWNER)->setObject('company', (string)$this->companyId)->setSubject('archive_user_deleted');
		self::assertSame([self::OWNER], $this->members->responsibleUsers($companies->find($this->companyId)));

		// Without any owner the administrators are told, and one can appoint an owner
		$user = $users->createUser($gone, 'Test-Password-' . bin2hex(random_bytes(8)));
		$this->members->add(self::OWNER, $this->companyId, $gone, 'owner');
		$this->members->setArchiveUser($gone, $this->companyId, $gone);
		$this->members->remove(self::OWNER, $this->companyId, self::OWNER);
		$user->delete();
		$told->setUser('admin');
		self::assertSame(1, $manager->getCount($told));
		$this->members->appointArchiveUser($this->companyId, self::OTHER);
		self::assertSame([[self::OTHER, 'owner', true]], array_map(static fn (array $m) => [$m['userId'], $m['role'], $m['archive']], $this->members->list(self::OTHER, $this->companyId)));
		self::assertNull(Server::get(AuditLogService::class)->verify($this->companyId));
		foreach ([self::OWNER, self::OTHER, 'admin'] as $uid) {
			$n = $manager->createNotification();
			$n->setApp('faktura')->setUser($uid)->setObject('company', (string)$this->companyId);
			$manager->markProcessed($n);
		}
	}

	public function testSecondCompanyGetsItsOwnArchiveFolder(): void {
		$second = Server::get(CompanyService::class)->create(self::OWNER, ['name' => 'Zweite: Firma/GmbH', 'countryCode' => 'DE']);
		try {
			self::assertSame('Faktura/Zweite Firma GmbH', $second->getReceiptsFolder());
			self::assertNull(Server::get(CompanyService::class)->get(self::OWNER, $this->companyId)->getReceiptsFolder());
		} finally {
			$db = Server::get(IDBConnection::class);
			foreach (['faktura_audit_log', 'faktura_company_users'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($second->getId())))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($second->getId())))->executeStatement();
		}
	}

	private function exportedInvoice(): array {
		$customerId = Server::get(CustomerService::class)->create(self::OWNER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'city' => 'Linz', 'postalCode' => '4020',
		])->getId();
		$documents = Server::get(DocumentService::class);
		$draft = $documents->create(self::OWNER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customerId,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		]);
		$invoice = $documents->finalize(self::OWNER, $this->companyId, $draft->getId());
		return [$invoice->getId(), Server::get(DocumentExportService::class)->export($this->companyId, $invoice->getId(), self::OWNER)];
	}

	/** Also when the previous holder has left the company, and in a request of the new one. */
	public function testArchivedInvoiceStaysTheSameFileAfterAHandover(): void {
		[$id, $files] = $this->exportedInvoice();
		$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'owner');
		$this->members->setArchiveUser(self::OTHER, $this->companyId, self::OTHER);
		$this->members->remove(self::OWNER, $this->companyId, self::OWNER);
		$export = Server::get(DocumentExportService::class);
		$session = Server::get(IUserSession::class);
		// A new request: the files of the previous holder are not mounted
		Server::get(\OC\Files\SetupManager::class)->tearDown();
		$session->setUser(Server::get(IUserManager::class)->get(self::OTHER));
		try {
			$backup = Server::get(BackupWriter::class)->write($this->companyId, self::OTHER);
			self::assertSame([2, 0], [$backup['files'], $backup['missingFiles']]);
			$again = $export->export($this->companyId, $id, self::OTHER);
			self::assertSame($files['pdf']->getId(), $again['pdf']->getId());
			self::assertSame($files['xml']->getId(), $again['xml']->getId());
			self::assertSame($files['pdf']->getId(), $export->archivedFile($this->companyId, $files['pdf']->getId())?->getId());
		} finally {
			$session->setUser(null);
		}
	}

	public function testAuditAnchorsAreCheckedAfterAHandover(): void {
		$anchors = Server::get(AuditAnchorService::class);
		self::assertNotNull($anchors->anchor($this->companyId));
		$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'owner');
		$this->members->setArchiveUser(self::OTHER, $this->companyId, self::OTHER);
		self::assertSame(['brokenEntry' => null, 'anchors' => 1, 'mismatches' => [], 'archiveError' => null], $anchors->verify($this->companyId));
		self::assertNotNull($anchors->anchor($this->companyId));
		self::assertSame(2, $anchors->verify($this->companyId)['anchors']);
	}
}
