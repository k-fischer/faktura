<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\InboxItem;
use OCA\Faktura\Db\InboxItemMapper;
use OCA\Faktura\Db\InboxSourceMapper;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Inbox\Imap\ImapClient;
use OCA\Faktura\Inbox\ImapConnector;
use OCA\Faktura\Inbox\ItemRecorder;
use OCA\Faktura\Inbox\MailboxImporter;
use OCA\Faktura\Inbox\RunResult;
use OCA\Faktura\Service\CompanyAccess;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ExpenseImportService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\FixedCostService;
use OCA\Faktura\Service\InboxService;
use OCA\Faktura\Service\MemberService;
use OCA\Faktura\Service\ReceiptScanService;
use OCA\Faktura\Service\StorableText;
use OCA\Faktura\Tests\Integration\ImapTestMail;
use OCA\Faktura\Tests\Unit\Expense\TestPdf;
use OCA\Faktura\Tests\Unit\Inbox\FakeStream;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/../ImapTestMail.php';
require_once dirname(__DIR__, 2) . '/Unit/Inbox/FakeStream.php';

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
		// Stores the notifications, otherwise they go nowhere
		Server::get(IAppManager::class)->loadApp('notifications');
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

	/** @return array<string, mixed> a folder source on /Scans */
	private function folderSource(): array {
		return $this->inbox->create(self::USER, $this->companyId, [
			'type' => 'folder', 'name' => 'Scanner', 'intervalMinutes' => 5, 'settings' => ['path' => '/Scans/', 'afterImport' => 'move', 'moveTo' => 'Importiert'],
		]);
	}

	private function longAgo(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_inbox_items')->set('created_at', $qb->createNamedParameter(time() - 3600, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
	}

	/** What a run that was killed leaves behind: a claimed item without an outcome */
	private function died(int $sourceId, string $key, string $content): void {
		$source = Server::get(InboxSourceMapper::class)->findInCompany($this->companyId, $sourceId);
		self::assertNotNull(Server::get(ItemRecorder::class)->claim($source, $key, hash('sha256', $content), 'rechnung.pdf', InboxItem::RUNNING));
		$this->longAgo();
	}

	public function testAFileOfARunThatDiedIsImportedByTheNextOne(): void {
		$content = ImapTestMail::PDF . '% died';
		$file = $this->files->newFolder('Scans')->newFile('rechnung.pdf', $content);
		$source = $this->folderSource();
		$this->died($source['id'], 'file:' . $file->getId(), $content);

		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertSame(1, $run['lastResult']['imported']);
		$this->assertCount(1, $this->drafts());
		$items = $this->inbox->items(self::USER, $this->companyId, $source['id']);
		$this->assertSame(['imported'], array_column($items, 'status'));
		$this->assertSame($this->drafts()[0]['id'], $items[0]['expenseId']);
	}

	public function testAFileThatKillsTheRunTwiceIsReportedInsteadOfBlockingTheSource(): void {
		$content = ImapTestMail::PDF . '% poison';
		$file = $this->files->newFolder('Scans')->newFile('rechnung.pdf', $content);
		$source = $this->folderSource();
		$this->died($source['id'], 'file:' . $file->getId(), $content);
		$recorder = Server::get(ItemRecorder::class);
		$entity = Server::get(InboxSourceMapper::class)->findInCompany($this->companyId, $source['id']);
		// The second run takes it again and dies as well
		$recorder->recover($entity, new RunResult());
		$this->assertFalse($recorder->seen($entity, 'file:' . $file->getId()));
		$this->assertNotNull($recorder->claim($entity, 'file:' . $file->getId(), null, 'rechnung.pdf', InboxItem::RUNNING));
		$this->assertNull($recorder->claim($entity, 'file:' . $file->getId(), null, 'rechnung.pdf', InboxItem::RUNNING), 'only one run takes it');
		$this->longAgo();

		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertSame(1, $run['lastResult']['failed']);
		$this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$sent = $qb->select($qb->func()->count('*'))->from('notifications')
			->where($qb->expr()->eq('app', $qb->createNamedParameter('faktura')))
			->andWhere($qb->expr()->eq('subject', $qb->createNamedParameter('inbox_item_failed')))
			->andWhere($qb->expr()->like('object_id', $qb->createNamedParameter($source['id'] . '-%')))->executeQuery()->fetchOne();
		$this->assertSame(1, (int)$sent, 'told once, not at every check');
		$this->assertSame(['died'], array_column($this->inbox->items(self::USER, $this->companyId, $source['id']), 'message'));
		$this->assertCount(0, $this->drafts());
	}

	public function testAFileWhoseDraftExistsAlreadyIsNotImportedTwice(): void {
		$content = ImapTestMail::PDF . '% died late';
		$scans = $this->files->newFolder('Scans');
		$file = $scans->newFile('rechnung.pdf', $content);
		$source = $this->folderSource();
		// The run died after creating the draft, before noting it
		Server::get(ExpenseImportService::class)->importFile(self::USER, $this->companyId, $file);
		$this->died($source['id'], 'file:' . $file->getId(), $content);

		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertNull($run['lastError']);
		$this->assertCount(1, $this->drafts());
		$this->assertTrue($scans->nodeExists('Importiert/rechnung.pdf'));
	}

	public function testAMailOfARunThatDiedIsImportedByTheNextOne(): void {
		$host = getenv('FAKTURA_TEST_IMAP_HOST');
		if (!is_string($host) || $host === '') {
			$this->markTestSkipped('No IMAP test server (FAKTURA_TEST_IMAP_HOST)');
		}
		$account = 'belege-' . bin2hex(random_bytes(4)) . '@faktura.test';
		$mails = ['RE-1.pdf' => ImapTestMail::PDF . '% lost', 'RE-2.pdf' => ImapTestMail::PDF . '% stored'];
		foreach ($mails as $name => $content) {
			ImapTestMail::send($host, 3025, 'Shop GmbH <billing@shop.example>', $account, 'Rechnung ' . $name, [$name => $content]);
		}
		$source = $this->inbox->create(self::USER, $this->companyId, [
			'type' => 'imap', 'name' => 'Rechnungen', 'intervalMinutes' => 15, 'password' => 'secret',
			'settings' => ['host' => $host, 'port' => 3143, 'security' => 'none', 'username' => $account, 'rules' => [], 'targetFolder' => 'Mail-Belege'],
		]);
		$this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertCount(2, $this->drafts());
		// As if the run had died: the first mail before its draft, the second one after it
		$db = Server::get(IDBConnection::class);
		$lost = array_values(array_filter($this->inbox->items(self::USER, $this->companyId, $source['id']), fn (array $i) => $i['fileName'] === 'RE-1.pdf'))[0];
		foreach ($this->inbox->items(self::USER, $this->companyId, $source['id']) as $item) {
			$file = Server::get(ExpenseMapper::class)->findInCompany($this->companyId, $item['expenseId'])->getSourceFileId();
			$qb = $db->getQueryBuilder();
			$qb->update('faktura_inbox_items')->set('status', $qb->createNamedParameter(InboxItem::RUNNING))->set('expense_id', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
				->set('message', $qb->createNamedParameter('file:' . $file))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($item['id'])))->executeStatement();
		}
		Server::get(ExpenseService::class)->delete(self::USER, $this->companyId, $lost['expenseId']);
		$this->longAgo();
		$qb = $db->getQueryBuilder();
		$qb->update('faktura_inbox_sources')->set('state', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($source['id'])))->executeStatement();

		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertNull($run['lastError']);
		$this->assertSame(1, $run['lastResult']['imported']);
		$this->assertCount(2, $this->drafts(), 'neither lost nor doubled');
		$this->assertCount(2, array_unique(array_column($this->inbox->items(self::USER, $this->companyId, $source['id']), 'expenseId')));
	}

	public function testWarningsReachThePersonWhoBooks(): void {
		$scans = $this->files->newFolder('Scans');
		foreach (['a', 'b'] as $name) {
			$html = '<p>Hosting Ltd</p><p>Rechnung Nr. 2026/0815</p><p>Datum: 03.11.2026</p><p>Total USD 20.00</p><p>Copy ' . $name . '</p>';
			$pdf = new \OCA\Faktura\Vendor\Dompdf\Dompdf();
			$pdf->loadHtml($html);
			$pdf->render();
			$scans->newFile($name . '.pdf', (string)$pdf->output());
		}
		$source = $this->folderSource();
		$this->assertSame(2, $this->inbox->runNow(self::USER, $this->companyId, $source['id'])['lastResult']['imported']);
		$drafts = $this->drafts();
		$this->assertCount(2, $drafts);
		$service = Server::get(ExpenseService::class);
		foreach ($drafts as $draft) {
			$this->assertSame('2026/0815', $draft['receiptNumber']);
			$this->assertStringContainsString('USD', (string)$draft['note']);
			$this->assertTrue($service->get(self::USER, $this->companyId, $draft['id'])['duplicate']);
		}
		// Sorted out: the other one is no duplicate any more
		$service->delete(self::USER, $this->companyId, $drafts[0]['id']);
		$this->assertFalse($service->get(self::USER, $this->companyId, $drafts[1]['id'])['duplicate']);
	}

	public function testFailedFilesAreToldEvenIfTheCheckEndsWithAnError(): void {
		$scans = $this->files->newFolder('Scans');
		$file = $scans->newFile('rechnung.pdf', ImapTestMail::PDF . '% poison');
		$source = $this->folderSource();
		$this->died($source['id'], 'file:' . $file->getId(), 'x');
		$entity = Server::get(InboxSourceMapper::class)->findInCompany($this->companyId, $source['id']);
		Server::get(ItemRecorder::class)->recover($entity, new RunResult());
		$this->died($source['id'], 'file:' . $file->getId(), 'x');
		$scans->delete();

		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertStringContainsString('not found', (string)$run['lastError']);
		$this->assertSame(1, $run['lastResult']['failed']);
	}

	public function testARecoveredFileIsMovedBeforeOthersAreTaken(): void {
		$content = ImapTestMail::PDF . '% late';
		$scans = $this->files->newFolder('Scans');
		$scans->newFile('a-older.pdf', ImapTestMail::PDF . '% older')->touch(time() - 86400);
		$file = $scans->newFile('rechnung.pdf', $content);
		$source = $this->inbox->create(self::USER, $this->companyId, [
			'type' => 'folder', 'name' => 'Scanner', 'intervalMinutes' => 5,
			'settings' => ['path' => '/Scans/', 'afterImport' => 'move', 'moveTo' => 'Importiert', 'maxFilesPerRun' => 1],
		]);
		Server::get(ExpenseImportService::class)->importFile(self::USER, $this->companyId, $file);
		$this->died($source['id'], 'file:' . $file->getId(), $content);

		$run = $this->inbox->runNow(self::USER, $this->companyId, $source['id']);
		$this->assertTrue($run['lastResult']['more']);
		$this->assertTrue($scans->nodeExists('Importiert/rechnung.pdf'));
	}

	/**
	 * One check of a mailbox with the mails 1 and 2 against a recorded server.
	 *
	 * @param list<string> $answers to the commands after the headers were fetched, without tag
	 * @param array<string, mixed> $state
	 * @param ?\Closure $onRead called before each literal (headers, mails)
	 * @return array{0: RunResult, 1: array<string, mixed>}
	 */
	private function checkMails(int $sourceId, array $answers, array $state = [], ?\Closure $onRead = null): array {
		$first = (int)($state['lastUid'] ?? 0) + 1;
		$lines = ['* OK [UIDVALIDITY 7] ok', 'F1 OK done', '* SEARCH ' . implode(' ', range($first, 2)), 'F2 OK done'];
		for ($uid = $first; $uid <= 2; $uid++) {
			$lines[] = self::headers($uid);
		}
		$lines[] = 'F3 OK done';
		foreach ($answers as $i => $answer) {
			$lines[] = str_replace('TAG', 'F' . ($i + 4), $answer);
		}
		$source = Server::get(InboxSourceMapper::class)->findInCompany($this->companyId, $sourceId);
		$result = new RunResult();
		$stream = new FakeStream(implode("\r\n", $lines) . "\r\n");
		$stream->onRead = $onRead;
		$state = Server::get(MailboxImporter::class)->runWith(
			new ImapClient($stream), $source, $source->settingsArray(), $state, static fn (): string => '', $result,
		);
		return [$result, $state];
	}

	/** A mailbox that takes long must not keep the others waiting, but still has to get on. */
	public function testLongCheckStopsAndTheNextOneGoesOn(): void {
		$id = $this->inbox->create(self::USER, $this->companyId, [
			'type' => 'imap', 'name' => 'Belege', 'password' => 'secret',
			'settings' => ['host' => 'imap.example.org', 'username' => 'belege', 'rules' => [], 'maxAgeDays' => 0],
		])['id'];
		$time = $this->createMock(ITimeFactory::class);
		// Start, first mail, second mail
		$time->method('getTime')->willReturnOnConsecutiveCalls(0, 0, 1000);
		$importer = new MailboxImporter(Server::get(ImapConnector::class), Server::get(ExpenseImportService::class), Server::get(ItemRecorder::class), Server::get(FixedCostService::class), $time, Server::get(LoggerInterface::class));
		$answers = ['* OK [UIDVALIDITY 7] ok', 'F1 OK done', '* SEARCH 1 2', 'F2 OK done', self::headers(1), self::headers(2), 'F3 OK done', self::message(1), 'F4 OK done', self::message(2), 'F5 OK done'];
		$source = Server::get(InboxSourceMapper::class)->findInCompany($this->companyId, $id);
		$result = new RunResult();
		$state = $importer->runWith(new ImapClient(new FakeStream(implode("\r\n", $answers) . "\r\n")), $source, $source->settingsArray(), [], static fn (): string => '', $result);
		self::assertSame([1, true, 1], [$result->checked, $result->more, $state['lastUid']]);
	}

	private static function headers(int $uid): string {
		$header = "From: Shop <billing@shop.example>\r\nSubject: Rechnung $uid\r\nMessage-ID: <$uid@shop.example>\r\n\r\n";
		return "* $uid FETCH (UID $uid RFC822.SIZE 100 FLAGS () BODY[HEADER.FIELDS (FROM TO CC DELIVERED-TO SUBJECT MESSAGE-ID DATE)] {" . strlen($header) . "}\r\n$header)";
	}

	private static function message(int $uid): string {
		$message = "Subject: Rechnung $uid\r\n\r\nohne Anhang";
		return "* $uid FETCH (UID $uid BODY[] {" . strlen($message) . "}\r\n$message)\r\nTAG OK done";
	}

	private function mailSource(): int {
		return (int)$this->inbox->create(self::USER, $this->companyId, [
			'type' => 'imap', 'name' => 'Rechnungen', 'intervalMinutes' => 15, 'password' => 'secret',
			'settings' => ['host' => 'imap.example.org', 'port' => 993, 'security' => 'ssl', 'username' => 'x', 'rules' => []],
		])['id'];
	}

	/** A MySQL without utf8mb4 refuses emojis: the mail must not stop the mailbox at every check. */
	public function testAnEmojiInASubjectIsReplacedWhereTheDatabaseCannotStoreIt(): void {
		$source = Server::get(InboxSourceMapper::class)->findInCompany($this->companyId, $this->mailSource());
		$db = $this->createMock(IDBConnection::class);
		$db->method('supports4ByteText')->willReturn(false);
		$recorder = new ItemRecorder(Server::get(InboxItemMapper::class), Server::get(ExpenseMapper::class), Server::get(ITimeFactory::class), new StorableText($db));
		$item = $recorder->claim($source, sha1('emoji'), null, "Größe \u{1F600}.pdf", InboxItem::RUNNING, ['sender' => "\u{1F600} Shop", 'subject' => "Rechnung \u{1F600}"]);
		self::assertNotNull($item);
		self::assertSame(['Größe ?.pdf', '? Shop', 'Rechnung ?'], [$item->getFileName(), $item->getSender(), $item->getSubject()]);
		$recorder->failed($item, "\u{1F600}");
		self::assertSame('?', $item->getMessage());
	}

	/** Anyone can send mails, and each reading with the Claude API costs money. */
	public function testOnlySoManyMailsADayAreReadWithThePaidAi(): void {
		$source = Server::get(InboxSourceMapper::class)->findInCompany($this->companyId, $this->mailSource());
		$recorder = Server::get(ItemRecorder::class);
		$claim = static fn (int $i, array $mail, string $status = InboxItem::RUNNING) => $recorder->claim($source, sha1('ai' . $i), hash('sha256', (string)$i), 'a.pdf', $status, $mail);
		$mail = ['sender' => 'a@example.org', 'subject' => 'x'];
		for ($i = 0; $i < 200; $i++) {
			$claim($i, $mail);
		}
		$claim(1000, []);
		$claim(1001, $mail, InboxItem::DUPLICATE);
		$db = $this->createMock(IDBConnection::class);
		$db->method('supports4ByteText')->willReturn(false);
		$asked = [];
		$scans = $this->createMock(ReceiptScanService::class);
		$scans->method('suggest')->willReturnCallback(static function (int $companyId, File $file, ?bool &$cut = null, bool $ai = true) use (&$asked): ?array {
			$asked[] = $ai;
			return null;
		});
		$imports = new ExpenseImportService(Server::get(CompanyAccess::class), Server::get(CompanyMapper::class), Server::get(ExpenseMapper::class), Server::get(ExpenseService::class), $scans, Server::get(FixedCostService::class), Server::get(IRootFolder::class), Server::get(IFactory::class), Server::get(IUserManager::class), Server::get(InboxItemMapper::class), Server::get(ITimeFactory::class), new StorableText($db));
		$import = fn (string $name, array $origin) => $imports->importFile(self::USER, $this->companyId, $imports->store(self::USER, $this->companyId, $name, "%PDF-1.4\n% $name\n"), "Rechnung \u{1F389}", $origin);
		$import('eins.pdf', ['a@example.org', 'x']);
		$claim(200, $mail);
		$import('zwei.pdf', ['a@example.org', 'x']);
		$import('aus-dem-ordner.pdf', []);
		self::assertSame([true, false, true], $asked);
		foreach (Server::get(ExpenseMapper::class)->findDrafts($this->companyId) as $expense) {
			self::assertStringContainsString('Rechnung ?', (string)$expense->getNote(), 'no emoji for a MySQL without utf8mb4');
		}
	}

	public function testAMailTheServerRefusesIsTriedOnceMoreAndThenLeftOut(): void {
		$id = $this->mailSource();
		$refused = ['TAG NO [UNAVAILABLE] try later', self::headers(1) . "\r\nTAG OK done"];

		[$result, $state] = $this->checkMails($id, $refused);
		$this->assertSame(0, $result->failed);
		$this->assertTrue($result->more);
		$this->assertSame(0, $state['lastUid']);
		$this->assertSame(['retry'], array_column($this->inbox->items(self::USER, $this->companyId, $id), 'status'));

		[$result, $state] = $this->checkMails($id, [...$refused, self::message(2)], $state);
		$this->assertSame(1, $result->failed);
		$this->assertSame(2, $result->checked, 'the other mail had its turn');
		$this->assertSame(2, $state['lastUid']);
		$items = $this->inbox->items(self::USER, $this->companyId, $id);
		$this->assertSame(['failed'], array_column($items, 'status'));
		$this->assertStringContainsString('try later', (string)$items[0]['message']);
	}

	public function testAMailThatCanBeReadAtTheSecondTryLeavesNoTrace(): void {
		$id = $this->mailSource();
		[, $state] = $this->checkMails($id, ['TAG NO busy', self::headers(1) . "\r\nTAG OK done"]);
		[$result, $state] = $this->checkMails($id, [self::message(1), self::message(2)], $state);
		$this->assertSame([0, 2], [$result->failed, $state['lastUid']]);
		$this->assertSame([], $this->inbox->items(self::USER, $this->companyId, $id));
	}

	/** With "only unread": the user opened the refused mail, so the search does not find it again */
	public function testARefusedMailThatDoesNotComeAgainIsReported(): void {
		$id = $this->mailSource();
		$this->checkMails($id, ['TAG NO busy', self::headers(1) . "\r\nTAG OK done"]);
		[$result] = $this->checkMails($id, [self::message(2)], ['uidValidity' => 7, 'lastUid' => 1]);
		$this->assertSame(1, $result->failed);
		$this->assertSame(['failed'], array_column($this->inbox->items(self::USER, $this->companyId, $id), 'status'));
	}

	/** A mail that needs too much memory ends the process, so it has to be noted before. */
	public function testAMailIsNotedWhileItIsRead(): void {
		$id = $this->mailSource();
		$notes = [];
		$items = fn (): array => array_map(static fn (array $i): string => $i['status'] . ' ' . $i['fileName'], $this->inbox->items(self::USER, $this->companyId, $id));
		[$result] = $this->checkMails($id, [self::message(1), self::message(2)], [], function () use (&$notes, $items): void {
			$notes[] = $items();
		});
		$this->assertSame([[], [], ['running Rechnung 1'], ['running Rechnung 2']], $notes);
		$this->assertSame(0, $result->failed);
		$this->assertSame([], $items());
	}

	public function testAMailThatEndsTheRunTwiceDoesNotBlockTheOthers(): void {
		$id = $this->mailSource();
		$key = sha1('unread|<1@shop.example>');
		$this->died($id, $key, 'x');
		$source = Server::get(InboxSourceMapper::class)->findInCompany($this->companyId, $id);
		Server::get(ItemRecorder::class)->recover($source, new RunResult());
		$this->assertSame(['retry'], array_column($this->inbox->items(self::USER, $this->companyId, $id), 'status'));
		$this->died($id, $key, 'x');

		// Only the second mail is fetched
		[$result, $state] = $this->checkMails($id, [self::message(2)]);
		$this->assertSame([1, 2], [$result->failed, $state['lastUid']]);
		$items = $this->inbox->items(self::USER, $this->companyId, $id);
		$this->assertSame([['failed', 'died']], array_map(static fn (array $i): array => [$i['status'], $i['message']], $items));
	}

	public function testAMailIsReadAfterARunThatDied(): void {
		$id = $this->mailSource();
		$this->died($id, sha1('unread|<1@shop.example>'), 'x');
		[$result, $state] = $this->checkMails($id, [self::message(1), self::message(2)]);
		$this->assertSame([0, 2], [$result->failed, $state['lastUid']]);
		$this->assertSame([], $this->inbox->items(self::USER, $this->companyId, $id));
	}

	public function testAReceiptThatWasNotReadCompletelyGetsANote(): void {
		$text = (string)gzcompress('BT /F1 12 Tf (Rechnung 123 vom 1. Dezember 2026, Gesamtbetrag 119,00 EUR inkl. 19 % MwSt.) Tj ET');
		$folder = $this->files->newFolder('Scans');
		$imports = Server::get(ExpenseImportService::class);
		$note = fn (string $pdf, string $name): ?string => Server::get(ExpenseMapper::class)->findInCompany(
			$this->companyId, $imports->importFile(self::USER, $this->companyId, $folder->newFile($name, $pdf))['created'][0]['id'],
		)->getNote();
		$this->assertNull($note(TestPdf::page([$text]), 'whole.pdf'));
		// Nothing could be read at all, and only the end is missing
		foreach ([[TestPdf::bomb('q ', 3)], [$text, TestPdf::bomb(' ', 33)]] as $i => $parts) {
			$this->assertMatchesRegularExpression('/too large to be read completely|zu groß, um es vollständig zu lesen/', (string)$note(TestPdf::page($parts), "cut-$i.pdf"));
		}
	}

	public function testAMailThatIsGoneMeanwhileIsSkipped(): void {
		$id = $this->mailSource();
		// Some servers answer with nothing, others refuse
		[$result, $state] = $this->checkMails($id, ['TAG OK done', 'TAG OK done', 'TAG NO no such message', 'TAG OK done']);
		$this->assertSame([0, false, 2], [$result->failed, $result->more, $state['lastUid']]);
		$this->assertSame([], $this->inbox->items(self::USER, $this->companyId, $id));
	}

	public function testANewReadingReplacesTheWarningsOfTheOldOne(): void {
		$imports = Server::get(ExpenseImportService::class);
		$first = $imports->withWarnings(self::USER, 'E-Mail von Shop', ['warnings' => ['guessed', 'ambiguous_total', 'currency'], 'currency' => 'USD']);
		$this->assertCount(3, explode("\n", (string)$first));
		$second = $imports->withWarnings(self::USER, $first, ['warnings' => ['currency'], 'currency' => 'CHF']);
		$this->assertStringContainsString('CHF', (string)$second);
		$this->assertStringNotContainsString('USD', (string)$second);
		$this->assertCount(2, explode("\n", (string)$second));
		$this->assertSame('E-Mail von Shop', $imports->withWarnings(self::USER, $second, ['warnings' => []]));
		$this->assertNull($imports->withWarnings(self::USER, null, null));
		$cut = $imports->withWarnings(self::USER, null, ['warnings' => ['incomplete', 'credit_note']]);
		$this->assertSame(explode("\n", (string)$cut)[1] ?? null, $imports->withWarnings(self::USER, $cut, ['warnings' => []]), 'still incomplete');
	}

	/** A source reads the files of its user, so only that user decides when a paused one runs. */
	public function testAPausedSourceIsStartedByItsUserOnly(): void {
		$other = 'faktura-inbox-other';
		$users = Server::get(IUserManager::class);
		if (!$users->userExists($other)) {
			$users->createUser($other, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		Server::get(MemberService::class)->add(self::USER, $this->companyId, $other, 'owner');
		$this->files->newFolder('Scans')->newFile('privat.pdf', ImapTestMail::PDF);
		$id = $this->folderSource()['id'];

		// Others may pause it, but then neither check nor resume it
		$this->assertFalse($this->inbox->update($other, $this->companyId, $id, ['enabled' => false])['enabled']);
		foreach ([
			fn () => $this->inbox->runNow($other, $this->companyId, $id),
			fn () => $this->inbox->runNow($other, $this->companyId, $id, true),
			fn () => $this->inbox->update($other, $this->companyId, $id, ['enabled' => true]),
		] as $start) {
			try {
				$start();
				$this->fail('Started by somebody else');
			} catch (ForbiddenException) {
			}
		}
		$this->inbox->checkAll(null);
		$this->assertSame([], $this->drafts());

		$this->assertTrue($this->inbox->update(self::USER, $this->companyId, $id, ['enabled' => true])['enabled']);
		$this->assertSame(1, $this->inbox->runNow($other, $this->companyId, $id)['lastResult']['imported']);
	}

	/** Every receipt becomes a file and a draft; anyone can send such a mail. */
	public function testAMailWithTooManyReceiptsIsReportedInsteadOfImported(): void {
		$id = $this->mailSource();
		$mail = static function (int $uid, int $count): string {
			$parts = '';
			for ($i = 0; $i < $count; $i++) {
				$parts .= "--b\r\nContent-Type: application/pdf; name=\"$uid-$i.pdf\"\r\n\r\n" . ImapTestMail::PDF . "% $uid-$i\r\n";
			}
			// Nested, as the limit for the parts of one level does not see it
			$message = "Subject: Rechnung $uid\r\nContent-Type: multipart/mixed; boundary=a\r\n\r\n--a\r\nContent-Type: multipart/mixed; boundary=b\r\n\r\n{$parts}--b--\r\n--a--\r\n";
			return "* $uid FETCH (UID $uid BODY[] {" . strlen($message) . "}\r\n$message)\r\nTAG OK done";
		};
		[$result, $state] = $this->checkMails($id, [$mail(1, 51), $mail(2, 2), 'TAG OK done']);
		$this->assertSame([1, 2, 2], [$result->failed, $result->imported, $state['lastUid']]);
		$this->assertCount(2, $this->drafts());
		$this->assertContains('too_many', array_column($this->inbox->items(self::USER, $this->companyId, $id), 'message'));
	}
}
