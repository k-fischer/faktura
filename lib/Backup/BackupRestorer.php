<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Backup;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\ChangedFigures;
use OCA\Faktura\Service\CompanyAccess;
use OCA\Faktura\Service\DesignService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\NumberRangeService;
use OCA\Faktura\Service\PaymentService;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Throwable;
use ZipArchive;

/**
 * Restores a backup ZIP (docs/backup.md) as a new company of the user.
 *
 * Every row gets a new id; references between rows, file ids and the audit
 * log are mapped to the new ids. Finalized documents and booked expenses
 * keep number, content and content hash; number ranges continue where they
 * were. The audit entries keep their hashes and the ids they were hashed
 * with (orig_company_id, orig_entity_id), so the chain still verifies and
 * continues with a "restore" entry.
 *
 * Files go into the archive of the restoring user, below the company's
 * invoice folder as before, or below a new folder when that one is already
 * in use (e.g. the original company still exists in this Nextcloud).
 *
 * Things that would act on their own are switched off: recurring invoices,
 * automatic reminders and receipt inbox mailboxes (their passwords are not in
 * the backup).
 *
 * A ZIP is not signed, so user ids in it are not believed: the restoring user
 * is the only member, and everything that runs for a user runs for them.
 * Only an administrator (occ) can take over the members.
 */
class BackupRestorer {
	use TTransactional;

	/** Files that were outside the invoice folder or held by another member */
	public const OTHER_FOLDER = 'Wiederhergestellt';

	public function __construct(
		private IDBConnection $db,
		private IRootFolder $rootFolder,
		private IUserManager $users,
		private AuditLogService $audit,
		private DesignService $design,
		private PaymentService $payments,
		private NumberRangeService $numbers,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private IAppConfig $config,
	) {
	}

	/**
	 * What a restore would do, without changing anything.
	 *
	 * @return array<string, mixed> result of BackupVerifier plus folder, otherMembers, recurring, inboxSources, reminders
	 */
	public function inspect(string $zipPath, string $userId): array {
		$check = BackupVerifier::verify($zipPath);
		if (!$check['ok']) {
			return $check + ['folder' => null, 'otherMembers' => [], 'recurring' => 0, 'inboxSources' => 0, 'reminders' => false];
		}
		$data = $this->open($zipPath);
		try {
			$company = $this->rows($data, 'faktura_companies')[0];
			$oldRoot = self::root($company['receipts_folder'] ?? null);
			return $check + [
				'folder' => $this->chooseRoot($this->rootFolder->getUserFolder($userId), $oldRoot),
				'otherMembers' => self::otherMembers($this->rows($data, 'faktura_company_users'), $userId),
				'recurring' => count(array_filter([...$this->rows($data, 'faktura_recurring'), ...$this->rows($data, 'faktura_fixed_costs')], static fn (array $r) => (bool)($r['active'] ?? true))),
				'inboxSources' => count(array_filter($this->rows($data, 'faktura_inbox_sources'), static fn (array $r) => (bool)($r['enabled'] ?? false))),
				'reminders' => self::disableReminders($company['dunning_settings'] ?? null) !== null,
			];
		} finally {
			$data->close();
		}
	}

	/**
	 * @param bool $keepUsers take over members and the users things run for; only for administrators
	 * @return array{companyId: int, name: string, rows: int, paused: array{recurring: int, inboxSources: int, reminders: bool}, otherMembers: list<string>, files: int, folder: string, warnings: list<string>}
	 * @throws ValidationException when the file is no intact backup
	 */
	public function restore(string $zipPath, string $userId, string $sha256, bool $keepUsers = false): array {
		$check = BackupVerifier::verify($zipPath);
		if (!$check['ok']) {
			throw new ValidationException(['file' => 'The backup is damaged or incomplete: ' . implode('; ', $check['errors'])]);
		}
		$zip = $this->open($zipPath);
		$created = [];
		$userFolder = $this->rootFolder->getUserFolder($userId);
		try {
			$company = $this->rows($zip, 'faktura_companies');
			if (count($company) !== 1) {
				throw new ValidationException(['file' => 'The backup does not hold exactly one company']);
			}
			$company = $company[0];
			$oldCompanyId = (int)$company['id'];
			$oldRoot = self::root($company['receipts_folder'] ?? null);
			$newRoot = $this->chooseRoot($userFolder, $oldRoot);
			$warnings = [];

			[$fileMap, $fileCount] = $this->restoreFiles($zip, $userFolder, $oldRoot, $newRoot, $created, $warnings);

			$result = $this->atomic(function () use ($zip, $company, $oldCompanyId, $oldRoot, $newRoot, $userId, $fileMap, $fileCount, $sha256, $keepUsers, &$warnings): array {
				return $this->restoreRows($zip, $company, $oldCompanyId, $oldRoot, $newRoot, $userId, $fileMap, $fileCount, $sha256, $keepUsers, $warnings);
			}, $this->db);

			$logo = $this->logo($zip);
			if ($logo !== null) {
				try {
					$this->design->restoreLogo($result['companyId'], $logo);
				} catch (Throwable $e) {
					$warnings[] = 'The logo could not be restored';
					$this->logger->warning('Restoring the logo failed: ' . $e->getMessage(), ['exception' => $e]);
				}
			}
			if ($this->audit->verify($result['companyId']) !== null) {
				$warnings[] = 'The audit log of the restored company does not verify';
			}
			return $result + ['files' => $fileCount, 'folder' => $newRoot, 'warnings' => $warnings];
		} catch (Throwable $e) {
			foreach (array_reverse($created) as $node) {
				try {
					$node->delete();
				} catch (Throwable) {
				}
			}
			throw $e;
		} finally {
			$zip->close();
		}
	}

	/**
	 * @param array<string, mixed> $company row of faktura_companies
	 * @param array<int, int> $fileMap
	 * @param list<string> $warnings
	 * @return array{companyId: int, name: string, rows: int, paused: array{recurring: int, inboxSources: int, reminders: bool}, otherMembers: list<string>}
	 */
	private function restoreRows(ZipArchive $zip, array $company, int $oldCompanyId, string $oldRoot, string $newRoot, string $userId, array $fileMap, int $fileCount, string $sha256, bool $keepUsers, array &$warnings): array {
		/** @var array<string, array<int, int>> $ids table => old id => new id */
		$ids = [];
		/** @var list<array{0: string, 1: int, 2: string, 3: string, 4: int}> $later table, new id, column, target table, old target id */
		$later = [];
		$rows = 0;
		$paused = ['recurring' => 0, 'inboxSources' => 0, 'reminders' => false];
		$leftovers = false;
		$now = $this->time->getTime();

		// The company
		$company['archive_user_id'] = $userId;
		$company['receipts_folder'] = $newRoot === DocumentExportService::DEFAULT_ROOT && ($company['receipts_folder'] ?? null) === null ? null : $newRoot;
		$company['backup_state'] = null;
		$company['backup_settings'] = self::moveBackupFolder($company['backup_settings'] ?? null, $oldRoot, $newRoot);
		// The bank sync needs its private key again (not in the backup) and a new consent
		$company['bank_sync_settings'] = self::disableBankSync($company['bank_sync_settings'] ?? null);
		// The original company may still remind the same customers
		$noReminders = self::disableReminders($company['dunning_settings'] ?? null);
		if ($noReminders !== null) {
			$company['dunning_settings'] = $noReminders;
			$paused['reminders'] = true;
		}
		foreach (BackupTables::REDACTED['faktura_companies'] as $column) {
			$company[$column] = null;
		}
		$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
		if (!array_key_exists('figures_changed_at', $company)) {
			// Up to version 0.12 the reports of the backup were calculated in another way, see ChangedFigures
			$company['figures_changed_at'] = version_compare((string)($manifest['app']['version'] ?? ''), '0.13.0', '<')
				? (int)strtotime((string)($manifest['createdAt'] ?? '')) + 1
				: ($this->config->getValueInt(Application::APP_ID, ChangedFigures::SINCE) ?: null);
		}
		$companyId = $this->insert('faktura_companies', $company, $warnings);
		$ids['faktura_companies'][$oldCompanyId] = $companyId;
		$rows++;

		$owner = false;
		foreach (BackupTables::TABLES as $table => $_) {
			if ($table === 'faktura_companies') {
				continue;
			}
			$inactive = 0;
			foreach ($this->rows($zip, $table) as $row) {
				$oldId = (int)$row['id'];
				$row['company_id'] = $companyId;
				foreach (BackupTables::REDACTED[$table] ?? [] as $column) {
					$row[$column] = null;
				}
				foreach (BackupTables::FILE_COLUMNS[$table] ?? [] as $column) {
					if (($row[$column] ?? null) !== null) {
						$row[$column] = $fileMap[(int)$row[$column]] ?? null;
					}
				}
				$deferred = [];
				foreach (BackupTables::REFERENCES[$table] ?? [] as $column => $target) {
					$old = $row[$column] ?? null;
					if ($old === null) {
						continue;
					}
					if ($target === $table) {
						$deferred[$column] = (int)$old;
						$row[$column] = null;
					} else {
						$row[$column] = $ids[$target][(int)$old] ?? null;
						if ($row[$column] === null && BackupTables::isRequired($table, $column)) {
							// Left over from a deleted record. No row has id 0, so it stays without a target.
							$row[$column] = 0;
							$leftovers = true;
							if ($table === 'faktura_inbox_items') {
								// Items of all deleted sources now share source 0, but (source_id, item_key) is unique
								$row['item_key'] = hash('sha256', $companyId . '|' . $old . '|' . $row['item_key']);
							}
						}
					}
				}
				if ($table === 'faktura_expense_parts' && $row['expense_id'] === 0) {
					// The reports read the expense of every part payment
					continue;
				}
				$acting = BackupTables::ACTING_USER[$table] ?? null;
				// A column missing in the backup gets the default of the database: a draft, and active
				if ($table === 'faktura_expenses' && ($row['status'] ?? null) === 'booked') {
					$acting = null;
				}
				// An inbox folder reads the files of its user: never anybody else's
				if ($acting !== null && (!$keepUsers || $table === 'faktura_inbox_sources' || !$this->users->userExists((string)($row[$acting] ?? '')))) {
					$row[$acting] = $userId;
				}
				switch ($table) {
					case 'faktura_company_users':
						if ($row['user_id'] === $userId) {
							$row['role'] = CompanyAccess::ROLE_OWNER;
							$owner = true;
						} elseif (!$keepUsers || !$this->users->userExists((string)$row['user_id'])) {
							continue 2;
						}
						break;
					case 'faktura_recurring':
						// The stored error names invoices by id (RecurringService::errors())
						$row['last_error'] = ($row['last_error'] ?? null) === null ? null : preg_replace_callback('/^\[[\ds?,]+\]/', static fn (array $m): string
							=> (string)preg_replace_callback('/\d+/', static fn (array $n): string => (string)($ids['faktura_documents'][(int)$n[0]] ?? 0), $m[0]), (string)$row['last_error']);
						// no break
					case 'faktura_fixed_costs':
						if ((bool)($row['active'] ?? true)) {
							$inactive++;
						}
						$row['active'] = false;
						break;
					case 'faktura_inbox_sources':
						if ((bool)($row['enabled'] ?? false)) {
							$inactive++;
						}
						$row['enabled'] = false;
						$row['running_since'] = null;
						break;
					case 'faktura_bank_connections':
						// Without session (not in the backup) the bank has to be connected again
						$row['status'] = 'expired';
						$row['running_since'] = null;
						$row['notified'] = 'expired';
						$row['accounts'] = self::remapBankAccounts($row['accounts'] ?? null, $ids['faktura_bank_accounts'] ?? []);
						break;
					case 'faktura_audit_log':
						// The hash covers the original ids
						$row['orig_company_id'] = $row['orig_company_id'] ?? $oldCompanyId;
						$row['orig_entity_id'] = $row['orig_entity_id'] ?? $row['entity_id'];
						$entityTable = BackupTables::AUDIT_ENTITIES[(string)$row['entity_type']] ?? null;
						if ($entityTable !== null && isset($ids[$entityTable][(int)$row['entity_id']])) {
							$row['entity_id'] = $ids[$entityTable][(int)$row['entity_id']];
						}
						break;
				}
				$newId = $this->insert($table, $row, $warnings);
				$ids[$table][$oldId] = $newId;
				foreach ($deferred as $column => $old) {
					$later[] = [$table, $newId, $column, $table, $old];
				}
				$rows++;
			}
			if ($table === 'faktura_recurring' || $table === 'faktura_fixed_costs') {
				$paused['recurring'] += $inactive;
			} elseif ($table === 'faktura_inbox_sources') {
				$paused['inboxSources'] = $inactive;
			}
		}
		foreach ($later as [$table, $newId, $column, $target, $old]) {
			$qb = $this->db->getQueryBuilder();
			$qb->update($table)
				->set($column, $qb->createNamedParameter($ids[$target][$old] ?? null, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($newId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
		// The backup may be older than this rule
		$this->payments->recalculateCorrectedDiscounts($companyId);
		$this->payments->recalculateOverpaid($companyId);
		if ($leftovers) {
			$warnings[] = 'Some records point to entries that were deleted before the backup was made. They were restored without that link';
		}
		if ($this->raiseNumberRanges($zip, $companyId)) {
			$warnings[] = 'Number ranges were moved on to the next free number';
		}
		if (!$owner) {
			$this->insert('faktura_company_users', [
				'company_id' => $companyId, 'user_id' => $userId, 'role' => CompanyAccess::ROLE_OWNER, 'created_at' => $now,
			], $warnings);
		}
		$this->audit->record($companyId, $userId, 'company', $companyId, 'restore', [
			'sha256' => $sha256,
			'createdAt' => (string)($manifest['createdAt'] ?? ''),
			'appVersion' => (string)($manifest['app']['version'] ?? ''),
			'originalCompanyId' => $oldCompanyId,
			'rows' => $rows,
			'files' => $fileCount,
		]);
		return ['companyId' => $companyId, 'name' => (string)$company['name'], 'rows' => $rows, 'paused' => $paused,
			'otherMembers' => self::otherMembers($this->rows($zip, 'faktura_company_users'), $userId)];
	}

	/**
	 * Backups written before the tables were read as one snapshot can hold an
	 * invoice that is newer than its number range. Without this the next
	 * invoice would get the same number again.
	 */
	private function raiseNumberRanges(ZipArchive $zip, int $companyId): bool {
		$used = [];
		foreach ($this->rows($zip, 'faktura_documents') as $row) {
			if (!($row['external'] ?? false)) {
				$used[(string)$row['type']][] = (string)$row['number'];
			}
		}
		$used['expense'] = array_column($this->rows($zip, 'faktura_expenses'), 'number');
		$used['cash'] = array_column($this->rows($zip, 'faktura_cash_entries'), 'number');
		$used[NumberRangeService::TYPE_CUSTOMER] = array_column($this->rows($zip, 'faktura_customers'), 'customer_number');
		$raised = false;
		foreach ($used as $type => $numbers) {
			$raised = $this->numbers->raise($companyId, (string)$type, array_filter(array_map('strval', $numbers))) || $raised;
		}
		return $raised;
	}

	/**
	 * Uploads the files of the backup into the archive user's files.
	 *
	 * @param list<\OCP\Files\Node> $created
	 * @param list<string> $warnings
	 * @return array{0: array<int, int>, 1: int} old file id => new file id, number of files
	 */
	private function restoreFiles(ZipArchive $zip, Folder $userFolder, string $oldRoot, string $newRoot, array &$created, array &$warnings): array {
		$index = json_decode((string)$zip->getFromName('files.json'), true);
		$map = [];
		$count = 0;
		$missing = 0;
		foreach (is_array($index) ? $index : [] as $entry) {
			if (($entry['missing'] ?? false) === true || !isset($entry['path'], $entry['fileId'])) {
				$missing++;
				continue;
			}
			$target = self::targetPath((string)$entry['path'], $oldRoot, $newRoot);
			$stream = $zip->getStream((string)$entry['path']);
			if ($stream === false) {
				throw new ValidationException(['file' => 'Missing in the backup: ' . $entry['path']]);
			}
			$folder = $this->folder($userFolder, dirname($target), $created);
			$file = $folder->newFile(self::freeName($folder, basename($target)), $stream);
			if (is_resource($stream)) {
				fclose($stream);
			}
			if (isset($entry['mtime'])) {
				try {
					$file->touch((int)$entry['mtime']);
				} catch (Throwable) {
				}
			}
			$created[] = $file;
			$map[(int)$entry['fileId']] = (int)$file->getId();
			$count++;
		}
		if ($missing > 0) {
			$warnings[] = 'Some files were already missing when the backup was made';
		}
		return [$map, $count];
	}

	/**
	 * Inserts one row with the columns the current schema knows.
	 *
	 * @param array<string, mixed> $row
	 * @param list<string> $warnings
	 */
	private function insert(string $table, array $row, array &$warnings): int {
		$class = BackupTables::TABLES[$table];
		$entity = new $class();
		$qb = $this->db->getQueryBuilder();
		$qb->insert($table);
		$unknown = [];
		foreach ($entity->getFieldTypes() as $property => $type) {
			$column = $entity->propertyToColumn($property);
			if ($column === 'id' || !array_key_exists($column, $row)) {
				continue;
			}
			$value = $row[$column];
			$qb->setValue($column, $qb->createNamedParameter($value, match (true) {
				$value === null => IQueryBuilder::PARAM_NULL,
				$type === 'integer' => IQueryBuilder::PARAM_INT,
				$type === 'boolean' => IQueryBuilder::PARAM_BOOL,
				default => IQueryBuilder::PARAM_STR,
			}));
			unset($row[$column]);
		}
		unset($row['id']);
		foreach (array_keys($row) as $column) {
			$unknown[] = $table . '.' . $column;
		}
		if ($unknown !== []) {
			$message = 'Columns unknown to this version were left out: ' . implode(', ', $unknown);
			if (!in_array($message, $warnings, true)) {
				$warnings[] = $message;
			}
		}
		$qb->executeStatement();
		return $qb->getLastInsertId();
	}

	/** @return list<array<string, mixed>> */
	private function rows(ZipArchive $zip, string $table): array {
		$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
		$name = $manifest['tables'][$table]['json'] ?? null;
		if (!is_string($name)) {
			return [];
		}
		$rows = json_decode((string)$zip->getFromName($name), true);
		return is_array($rows) ? array_values($rows) : [];
	}

	/** @return array{content: string, mime: string}|null */
	private function logo(ZipArchive $zip): ?array {
		foreach (['png' => 'image/png', 'jpg' => 'image/jpeg'] as $ext => $mime) {
			$content = $zip->getFromName('files/_logo/logo.' . $ext);
			if (is_string($content) && $content !== '') {
				return ['content' => $content, 'mime' => $mime];
			}
		}
		return null;
	}

	private function open(string $zipPath): ZipArchive {
		$zip = new ZipArchive();
		if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
			throw new ValidationException(['file' => 'Not a ZIP file']);
		}
		return $zip;
	}

	/**
	 * @param list<array<string, mixed>> $members
	 * @return list<string>
	 */
	private static function otherMembers(array $members, string $userId): array {
		return array_values(array_diff(array_map('strval', array_column($members, 'user_id')), [$userId]));
	}

	/** The old invoice folder when it is free, otherwise "<folder> (wiederhergestellt)", "… 2", … */
	private function chooseRoot(Folder $userFolder, string $oldRoot): string {
		for ($i = 1; ; $i++) {
			$candidate = match ($i) {
				1 => $oldRoot,
				2 => $oldRoot . ' (wiederhergestellt)',
				default => $oldRoot . ' (wiederhergestellt ' . ($i - 1) . ')',
			};
			try {
				$node = $userFolder->get($candidate);
			} catch (NotFoundException) {
				return $candidate;
			}
			if ($node instanceof Folder && $node->getDirectoryListing() === []) {
				return $candidate;
			}
		}
	}

	public static function root(?string $receiptsFolder): string {
		return trim((string)($receiptsFolder ?: DocumentExportService::DEFAULT_ROOT), '/');
	}

	/**
	 * Path in the archive user's files for an entry of the backup: below the
	 * new invoice folder, files from elsewhere in "<folder>/Wiederhergestellt".
	 */
	public static function targetPath(string $zipPath, string $oldRoot, string $newRoot): string {
		$path = (string)preg_replace('#^files/#', '', $zipPath);
		$path = implode('/', array_filter(explode('/', $path), static fn (string $s) => $s !== '' && $s !== '.' && $s !== '..'));
		if (str_starts_with($path, '_other/')) {
			return $newRoot . '/' . self::OTHER_FOLDER . '/' . substr($path, strlen('_other/'));
		}
		if (str_starts_with($path, $oldRoot . '/')) {
			return $newRoot . '/' . substr($path, strlen($oldRoot) + 1);
		}
		return $newRoot . '/' . self::OTHER_FOLDER . '/' . $path;
	}

	/** Bank sync settings of a restored company: switched off, everything else kept. */
	public static function disableBankSync(mixed $json): ?string {
		$data = is_string($json) ? json_decode($json, true) : null;
		if (!is_array($data)) {
			return null;
		}
		$data['enabled'] = false;
		return json_encode($data, JSON_THROW_ON_ERROR);
	}

	/** Reminder settings with the automatic run switched off, or null when it is off already. */
	public static function disableReminders(mixed $json): ?string {
		$data = is_string($json) ? json_decode($json, true) : null;
		if (!is_array($data) || !is_array($data['auto'] ?? null) || ($data['auto']['mode'] ?? 'off') === 'off') {
			return null;
		}
		$data['auto']['mode'] = 'off';
		$data['auto']['runAs'] = null;
		return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}

	/**
	 * Points the account assignment of a restored bank connection to the
	 * new bank account ids.
	 *
	 * @param array<int, int> $accountIds old id => new id
	 */
	public static function remapBankAccounts(mixed $json, array $accountIds): ?string {
		$data = is_string($json) ? json_decode($json, true) : null;
		if (!is_array($data)) {
			return null;
		}
		foreach ($data as $i => $account) {
			if (is_array($account) && isset($account['bankAccountId'])) {
				$data[$i]['bankAccountId'] = $accountIds[(int)$account['bankAccountId']] ?? null;
			}
		}
		return json_encode(array_values($data), JSON_THROW_ON_ERROR);
	}

	/** Moves a custom backup target folder below the old invoice folder along with it. */
	public static function moveBackupFolder(?string $settings, string $oldRoot, string $newRoot): ?string {
		$data = $settings !== null ? json_decode($settings, true) : null;
		if (!is_array($data) || !is_string($data['folder'] ?? null) || $oldRoot === $newRoot) {
			return $settings;
		}
		$folder = trim($data['folder'], '/');
		if ($folder === $oldRoot || str_starts_with($folder, $oldRoot . '/')) {
			$data['folder'] = $newRoot . substr($folder, strlen($oldRoot));
		}
		return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}

	/** @param list<\OCP\Files\Node> $created */
	private function folder(Folder $folder, string $path, array &$created): Folder {
		foreach (explode('/', $path) as $segment) {
			if ($segment === '' || $segment === '.') {
				continue;
			}
			try {
				$next = $folder->get($segment);
			} catch (NotFoundException) {
				$next = $folder->newFolder($segment);
				$created[] = $next;
			}
			if (!$next instanceof Folder) {
				throw new ValidationException(['file' => sprintf('"%s" exists but is not a folder.', $segment)]);
			}
			$folder = $next;
		}
		return $folder;
	}

	private static function freeName(Folder $folder, string $name): string {
		$candidate = $name;
		$dot = strrpos($name, '.');
		for ($i = 2; $folder->nodeExists($candidate); $i++) {
			$candidate = $dot === false ? $name . ' (' . $i . ')' : substr($name, 0, $dot) . ' (' . $i . ')' . substr($name, $dot);
		}
		return $candidate;
	}
}
