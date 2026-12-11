<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Inbox\Imap\ImapClient;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\InboxService;
use OCA\Faktura\Tests\Integration\ImapTestMail;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../ImapTestMail.php';

/**
 * Receipt inbox against the real database and files. The mailbox test
 * needs an IMAP server: build-tools/ci-integration.sh starts GreenMail and
 * sets FAKTURA_TEST_IMAP_HOST.
 */
final class InboxServiceTest extends TestCase {
	private const TABLES = ['faktura_inbox_items', 'faktura_inbox_sources', 'faktura_expense_lines', 'faktura_expenses', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-inbox-test';

	private InboxService $inbox;
	private int $companyId;
	private Folder $files;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->inbox = Server::get(InboxService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Inbox Test e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
		$this->files = Server::get(IRootFolder::class)->getUserFolder(self::USER);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		foreach (['Faktura', 'Scans', 'Mail-Belege'] as $name) {
			if ($this->files->nodeExists($name)) {
				$this->files->get($name)->delete();
			}
		}
	}

	/** @return list<array<string, mixed>> drafts with their note */
	private function drafts(): array {
		return array_map(fn ($e) => $e->jsonSerialize(), Server::get(ExpenseMapper::class)->findAllInCompany($this->companyId));
	}

	public function testFolderSourceImportsOnceAndMovesFiles(): void {
		$scans = $this->files->newFolder('Scans');
		$scans->newFile('rechnung-a.pdf', ImapTestMail::PDF . '% a');
		$scans->newFile('notiz.txt', 'not a receipt');
		$source = $this->inbox->create(self::USER, $this->companyId, [
			'type' => 'folder', 'name' => 'Scanner', 'intervalMinutes' => 5,
			'settings' => ['path' => '/Scans/', 'afterImport' => 'move', 'moveTo' => 'Importiert'],
		]);
		$this->assertSame('Scans', $source['settings']['path']);

		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertNull($run['lastError']);
		$this->assertSame(1, $run['lastResult']['imported']);
		$this->assertCount(1, $this->drafts());
		$this->assertTrue($scans->nodeExists('Importiert/rechnung-a.pdf'));
		$this->assertFalse($scans->nodeExists('rechnung-a.pdf'));
		// The draft still finds its receipt after the move
		$draft = $this->drafts()[0];
		$this->assertSame('rechnung-a.pdf', Server::get(ExpenseService::class)->receiptFile(self::USER, $this->companyId, $draft['id'])->getName());

		// Same content again under another name: a duplicate, no new draft
		$scans->newFile('rechnung-a-kopie.pdf', ImapTestMail::PDF . '% a');
		$scans->newFile('rechnung-b.pdf', ImapTestMail::PDF . '% b');
		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertSame(['checked' => 2, 'imported' => 1, 'duplicates' => 1, 'failed' => 0], array_intersect_key($run['lastResult'], ['checked' => 1, 'imported' => 1, 'duplicates' => 1, 'failed' => 1]));
		$this->assertCount(2, $this->drafts());
		// Nothing new: nothing happens
		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertSame(0, $run['lastResult']['checked']);
		$this->assertCount(3, $this->inbox->items(self::USER, $this->companyId, $source['id']));
	}

	public function testInvalidSettingsAreRejected(): void {
		try {
			$this->inbox->create(self::USER, $this->companyId, ['type' => 'imap', 'name' => 'Mail', 'intervalMinutes' => 1,
				'settings' => ['host' => '', 'rules' => [['subject' => '/(/']]]]);
			$this->fail('expected a validation error');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('intervalMinutes', $e->errors);
			$this->assertArrayHasKey('settings.host', $e->errors);
			$this->assertArrayHasKey('settings.username', $e->errors);
			$this->assertArrayHasKey('settings.rules.0.subject', $e->errors);
			$this->assertArrayHasKey('password', $e->errors);
		}
	}

	public function testMailboxSourceWithRules(): void {
		$host = getenv('FAKTURA_TEST_IMAP_HOST');
		if (!is_string($host) || $host === '') {
			$this->markTestSkipped('No IMAP test server (FAKTURA_TEST_IMAP_HOST)');
		}
		$account = 'belege-' . bin2hex(random_bytes(4)) . '@faktura.test';
		ImapTestMail::send($host, 3025, 'Shop GmbH <billing@shop.example>', $account, 'Ihre Rechnung Nr. 1', ['RE-1.pdf' => ImapTestMail::PDF . '% 1', 'AGB.pdf' => ImapTestMail::PDF . '% agb']);
		ImapTestMail::send($host, 3025, 'Shop GmbH <billing@shop.example>', $account, '1. Mahnung zur Rechnung Nr. 1', ['RE-1.pdf' => ImapTestMail::PDF . '% 1']);
		ImapTestMail::send($host, 3025, 'Newsletter <news@other.example>', $account, 'Neue Angebote', ['flyer.pdf' => ImapTestMail::PDF . '% flyer']);

		$source = $this->inbox->create(self::USER, $this->companyId, [
			'type' => 'imap', 'name' => 'Rechnungen', 'intervalMinutes' => 15, 'password' => 'secret',
			'settings' => [
				'host' => $host, 'port' => 3143, 'security' => 'none', 'username' => $account,
				'rules' => [['from' => 'shop.example', 'subject' => 'rechnung', 'filename' => '/^RE-/', 'exclude' => 'Mahnung']],
				'markSeen' => true, 'moveTo' => 'Erledigt', 'targetFolder' => 'Mail-Belege',
			],
		]);
		$this->assertTrue($source['hasPassword']);
		$this->assertArrayNotHasKey('password', $source['settings']);
		$stored = Server::get(IDBConnection::class)->getQueryBuilder();
		$stored->select('secret')->from('faktura_inbox_sources')->where($stored->expr()->eq('id', $stored->createNamedParameter($source['id'])));
		$this->assertStringNotContainsString('secret', (string)$stored->executeQuery()->fetchOne());

		$test = $this->inbox->testMailbox(self::USER, $this->companyId, $source['settings'], '', $source['id']);
		$this->assertTrue($test['ok']);
		$this->assertContains('INBOX', $test['mailboxes']);

		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertNull($run['lastError']);
		$this->assertSame(3, $run['lastResult']['checked']);
		$this->assertSame(1, $run['lastResult']['imported']);
		$drafts = $this->drafts();
		$this->assertCount(1, $drafts);
		$this->assertStringContainsString('billing@shop.example', (string)$drafts[0]['note']);
		$this->assertStringContainsString('Ihre Rechnung Nr. 1', (string)$drafts[0]['note']);
		$this->assertTrue($this->files->nodeExists('Mail-Belege/RE-1.pdf'));
		$this->assertFalse($this->files->nodeExists('Mail-Belege/AGB.pdf'));

		// The invoice mail was moved; the reminder and the newsletter stay unread in the inbox
		$imap = ImapClient::connect($host, 3143, 'none', false, $account, 'secret');
		$imap->select('INBOX');
		$this->assertCount(2, $imap->search(['unseen' => true]));
		$imap->select('Erledigt');
		$this->assertCount(1, $imap->search([]));
		$imap->logout();

		// A second run finds nothing new
		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertSame(0, $run['lastResult']['checked']);
		// Rescan from the start: the remaining mails are checked again, nothing is imported twice
		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id'], true);
		$this->assertSame(2, $run['lastResult']['checked']);
		$this->assertSame(0, $run['lastResult']['imported']);
		$this->assertCount(1, $this->drafts());
	}

	public function testWrongPasswordIsReported(): void {
		$host = getenv('FAKTURA_TEST_IMAP_HOST');
		if (!is_string($host) || $host === '') {
			$this->markTestSkipped('No IMAP test server (FAKTURA_TEST_IMAP_HOST)');
		}
		$result = $this->inbox->testMailbox(self::USER, $this->companyId, ['host' => $host, 'port' => 3993, 'security' => 'ssl', 'username' => 'x@faktura.test'], 'x', null);
		$this->assertFalse($result['ok']);
		// GreenMail's certificate is self-signed
		$this->assertContains($result['kind'], ['tls', 'connect']);
	}
}
