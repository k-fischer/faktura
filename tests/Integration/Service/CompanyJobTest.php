<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\BackgroundJob\CompanyJob;
use OCA\Faktura\BackgroundJob\DunningJob;
use OCA\Faktura\BackgroundJob\ExpenseInboxJob;
use OCA\Faktura\BackgroundJob\RecurringInvoiceJob;
use OCA\Faktura\Db\InboxSourceMapper;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\InboxService;
use OCP\BackgroundJob\IJobList;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** A PDF that uses up the memory ends the PHP process: each company needs a job of its own. */
final class CompanyJobTest extends TestCase {
	private const USER = 'faktura-jobs-test';
	/** @var list<int> */
	private array $companies = [];
	private IJobList $jobs;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		foreach (['Erste', 'Zweite'] as $name) {
			$this->companies[] = Server::get(CompanyService::class)->create(self::USER, ['name' => $name . ' e.U.', 'countryCode' => 'AT'])->getId();
		}
		$this->jobs = Server::get(IJobList::class);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ($this->companies as $id) {
			foreach (['faktura_inbox_sources', 'faktura_audit_log', 'faktura_company_users'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
		$this->jobs->remove(CompanyJob::class);
		$files = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($files->nodeExists('Scans')) {
			$files->get('Scans')->delete();
		}
	}

	/** @return list<bool> for each company */
	private function queued(string $task): array {
		return array_map(fn (int $id): bool => $this->jobs->has(CompanyJob::class, ['task' => $task, 'companyId' => $id]), $this->companies);
	}

	public function testEachCompanyIsQueuedAndRunsAlone(): void {
		Server::get(IRootFolder::class)->getUserFolder(self::USER)->newFolder('Scans');
		$sources = [];
		foreach ($this->companies as $id) {
			$sources[] = Server::get(InboxService::class)->create(self::USER, $id, ['type' => 'folder', 'name' => 'Scanner', 'settings' => ['path' => 'Scans']])['id'];
		}
		foreach ([CompanyJob::RECURRING => RecurringInvoiceJob::class, CompanyJob::DUNNING => DunningJob::class, CompanyJob::INBOX => ExpenseInboxJob::class] as $task => $class) {
			self::assertSame([false, false], $this->queued($task));
			$job = Server::get($class);
			$job->setId('0');
			$job->start($this->jobs);
			self::assertSame([true, true], $this->queued($task), $task);
		}
		$runs = fn (): array => array_map(fn (int $company, int $id): bool => Server::get(InboxSourceMapper::class)->findInCompany($company, $id)->getLastRunAt() !== null, $this->companies, $sources);
		self::assertSame([false, false], $runs(), 'nothing runs in the shared job');

		foreach ([CompanyJob::RECURRING, CompanyJob::DUNNING, CompanyJob::INBOX] as $task) {
			$job = Server::get(CompanyJob::class);
			$job->setId('0');
			$job->setArgument(['task' => $task, 'companyId' => $this->companies[1]]);
			$job->start($this->jobs);
			self::assertSame([true, false], $this->queued($task), $task . ': done for one company only');
		}
		self::assertSame([false, true], $runs());
	}
}
