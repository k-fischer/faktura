<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Backup\BackupSettings;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Service\BackupService;

/**
 * Backup export of a company (docs/backup.md): settings, back up now, list
 * and check stored backups. Owners only, as in the settings page. The ZIP
 * itself is not returned; it lies in the target folder in Nextcloud Files.
 */
class BackupTools implements ToolProvider {
	public function __construct(
		private BackupService $backups,
	) {
	}

	public function tools(): array {
		return [
			new Tool('get_backup_settings', 'backup', 'Get backup settings',
				'Settings of the automatic backup export (enabled, interval, target folder, number kept), the last run with its error and the backups stored in the target folder.',
				Schema::company(),
				fn (Args $a, string $u) => $this->backups->get($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('update_backup_settings', 'backup', 'Change backup settings',
				'Turns the automatic backup export on or off and sets interval, target folder (in the Files of the archive user; empty = "<invoice folder>/Sicherungen") and how many backups are kept (0 = all). Only the given fields change.',
				Schema::company([
					'enabled' => Schema::bool('Write backups automatically'),
					'interval' => Schema::string('How often', array_keys(BackupSettings::INTERVALS)),
					'folder' => Schema::string('Target folder in Nextcloud Files; empty for the default'),
					'keep' => Schema::int('Number of backups kept; older ones go to the trash bin. 0 keeps all.'),
				]),
				fn (Args $a, string $u) => $this->backups->save($u, $a->companyId(), $a->input()),
				idempotent: true),
			new Tool('run_backup', 'backup', 'Back up now',
				'Writes a backup ZIP (all data as JSON/CSV plus PDFs, e-invoice XML and receipts) into the target folder now and removes the oldest beyond the number kept. Returns the new state; "ok" is false when it failed.',
				Schema::company(),
				fn (Args $a, string $u) => $this->backups->runNow($u, $a->companyId())),
			new Tool('list_backups', 'backup', 'List backups',
				'Backup ZIPs of the company in the target folder, newest first, with file id, size and time.',
				Schema::company(),
				fn (Args $a, string $u) => $this->backups->list($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('verify_backup', 'backup', 'Check a backup',
				'Checks a stored backup ZIP (file id from list_backups): every file against its SHA-256 checksum and the row counts against the manifest.',
				Schema::company(['fileId' => Schema::int('File id of the backup ZIP')], ['fileId']),
				fn (Args $a, string $u) => $this->backups->verify($u, $a->companyId(), $a->int('fileId')),
				readOnly: true, idempotent: true),
		];
	}
}
