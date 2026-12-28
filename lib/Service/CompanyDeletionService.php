<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\BankConnectionMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUser;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Deletes a company with everything in the database.
 *
 * It may hold invoices and bookings that have to be kept by law, so a backup
 * is stored first, and without it nothing is deleted. It holds all records
 * with the audit log and can be restored (docs/backup.md). The files of the
 * company (invoices, receipts, backups) are not touched.
 */
class CompanyDeletionService {
	use TTransactional;

	public function __construct(
		private IDBConnection $db,
		private CompanyMapper $companies,
		private CompanyUserMapper $memberships,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private BackupService $backups,
		private AuditLogService $audit,
		private AuditLogEntryMapper $auditEntries,
		private BankConnectionMapper $connections,
		private BankSyncService $bankSync,
		private DesignService $design,
		private IAppConfig $config,
		private IUserManager $users,
		private INotificationManager $notifications,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * For the question before: what has to be kept by law, and where the backup goes.
	 *
	 * @return array{invoices: int, expenses: int, cashEntries: int, retentionYears: int, backupFolder: string, archiveUser: ?string, otherMembers: int}
	 */
	public function preview(string $userId, int $companyId): array {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		$holder = (string)$company->getArchiveUserId();
		return [
			'invoices' => $this->count('faktura_documents', $companyId, static fn (IQueryBuilder $qb) => $qb
				->andWhere($qb->expr()->in('type', $qb->createNamedParameter(['invoice', 'credit_note'], IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->neq('status', $qb->createNamedParameter('draft')))),
			'expenses' => $this->count('faktura_expenses', $companyId, static fn (IQueryBuilder $qb) => $qb
				->andWhere($qb->expr()->neq('status', $qb->createNamedParameter('draft')))),
			'cashEntries' => $this->count('faktura_cash_entries', $companyId),
			'retentionYears' => $this->countries->get($company->getCountryCode())->getRetentionYears(),
			'backupFolder' => $this->backups->folderOf($company),
			// Only if the files are somebody else's
			'archiveUser' => $holder === $userId ? null : ($this->users->getDisplayName($holder) ?? $holder),
			'otherMembers' => count($this->memberships->findByCompany($companyId)) - 1,
		];
	}

	/**
	 * @param string $name name of the company, typed in to confirm
	 * @return array{backup: string} path of the backup in the files of the archive user
	 */
	public function delete(string $userId, int $companyId, string $name): array {
		$this->access->requireOwner($userId, $companyId);
		if (trim($name) !== trim($this->companies->find($companyId)->getName())) {
			throw new ValidationException(['name' => 'This is not the name of the company']);
		}
		$before = $this->auditEntries->findLatest($companyId)?->getHash();
		$backup = $this->backups->runBeforeDeletion($userId, $companyId);

		[$company, $connections, $members] = $this->atomic(function () use ($companyId, $userId, $before): array {
			$this->audit->lock($companyId);
			// May have been taken away while the backup was written
			$this->access->requireOwner($userId, $companyId);
			// The backup is the only entry since then: whatever else was recorded may be missing in it
			if ($this->auditEntries->findLatest($companyId)?->getPrevHash() !== $before) {
				throw new FinalizationException('changed', 'The company was changed in the meantime, so nothing was deleted. Please try again.');
			}
			$read = [$this->companies->find($companyId), $this->connections->findByCompany($companyId), $this->memberships->findByCompany($companyId)];
			foreach (array_reverse(array_keys(BackupTables::TABLES)) as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)
					->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
			return $read;
		}, $this->db);

		// The audit log is gone, so this is the only trace on the server
		$this->logger->warning('Faktura: a company was deleted', ['company' => $companyId, 'user' => $userId, 'backup' => $backup['path']]);
		try {
			$this->cleanUp($company, $connections);
			$this->notify($company, $members, $userId, $backup['path']);
		} catch (\Throwable $e) {
			// The company is deleted either way
			$this->logger->warning('Faktura: cleaning up after a deleted company failed', ['exception' => $e, 'company' => $companyId]);
		}
		return ['backup' => $backup['path']];
	}

	/**
	 * What is stored outside the tables.
	 *
	 * @param list<\OCA\Faktura\Db\BankConnection> $connections
	 */
	private function cleanUp(Company $company, array $connections): void {
		$companyId = (int)$company->getId();
		foreach ([FixedCostService::CONFIG_DISMISSED, FixedCostService::CONFIG_DIGEST, DunningAutoService::CONFIG_STATE] as $key) {
			$this->config->deleteKey(Application::APP_ID, $key . $companyId);
		}
		$this->design->forgetLogo($companyId);
		foreach (['backup', 'company'] as $type) {
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)->setObject($type, (string)$companyId);
			$this->notifications->markProcessed($n);
		}
		$this->bankSync->closeDeleted($company, $connections);
	}

	/** @param list<CompanyUser> $members */
	private function notify(Company $company, array $members, string $userId, string $backup): void {
		foreach ($members as $member) {
			if ($member->getUserId() === $userId) {
				continue;
			}
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)
				->setUser($member->getUserId())
				->setDateTime(new \DateTime('@' . $this->time->getTime()))
				->setObject('company', (string)$company->getId())
				->setSubject('company_deleted', [
					'company' => $company->getName(), 'by' => $userId,
					'backup' => $member->getUserId() === $company->getArchiveUserId() ? $backup : '',
				]);
			$this->notifications->notify($n);
		}
	}

	/** @param ?callable(IQueryBuilder): mixed $filter */
	private function count(string $table, int $companyId, ?callable $filter = null): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from($table)
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		if ($filter !== null) {
			$filter($qb);
		}
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
