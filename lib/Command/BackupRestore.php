<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Command;

use OCA\Faktura\Backup\BackupRestorer;
use OCA\Faktura\Exception\ValidationException;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ faktura:backup:restore <zip> <user>: restores a backup from the
 * server's disk as a new company owned by the user (docs/backup.md). Unlike
 * a restore in the app it takes over the other members.
 */
class BackupRestore extends Command {
	public function __construct(
		private BackupRestorer $restorer,
		private IUserManager $users,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('faktura:backup:restore')
			->setDescription('Restores a Faktura backup ZIP as a new company owned by a user')
			->addArgument('file', InputArgument::REQUIRED, 'Path of the ZIP file')
			->addArgument('user', InputArgument::REQUIRED, 'Nextcloud user who owns the new company and holds its archive')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would happen');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$path = (string)$input->getArgument('file');
		$user = (string)$input->getArgument('user');
		if (!is_file($path) || !is_readable($path)) {
			$output->writeln('<error>File not found or not readable.</error>');
			return self::FAILURE;
		}
		if (!$this->users->userExists($user)) {
			$output->writeln('<error>Unknown user.</error>');
			return self::FAILURE;
		}
		$r = $this->restorer->inspect($path, $user);
		foreach ($r['errors'] as $error) {
			$output->writeln('<error>' . SafeText::of($error) . '</error>');
		}
		if (!$r['ok']) {
			return self::FAILURE;
		}
		$output->writeln(sprintf('Company %s, backup of %s (Faktura %s): %d rows, %d files',
			SafeText::of($r['company']['name'] ?? ''), SafeText::of($r['createdAt']), SafeText::of($r['appVersion']), $r['rows'], $r['files']));
		$output->writeln('Files go to: ' . SafeText::of($r['folder']));
		foreach ($r['warnings'] as $warning) {
			$output->writeln('<comment>' . SafeText::of($warning) . '</comment>');
		}
		$members = array_filter($r['otherMembers'], $this->users->userExists(...));
		$missing = array_diff($r['otherMembers'], $members);
		if ($members !== []) {
			$output->writeln('<comment>These users become members again, with their role from the backup: ' . SafeText::of(implode(', ', $members)) . '</comment>');
		}
		if ($missing !== []) {
			$output->writeln('<comment>Members not in this Nextcloud (left out): ' . SafeText::of(implode(', ', $missing)) . '</comment>');
		}
		if ($input->getOption('dry-run')) {
			return self::SUCCESS;
		}
		try {
			$result = $this->restorer->restore($path, $user, (string)hash_file('sha256', $path), true);
		} catch (ValidationException $e) {
			$output->writeln('<error>' . SafeText::of(implode('; ', $e->errors)) . '</error>');
			return self::FAILURE;
		}
		if ($result['paused']['recurring'] > 0) {
			$output->writeln(sprintf('<comment>%d recurring invoices were paused; turn them on again once the original company no longer sends them.</comment>', $result['paused']['recurring']));
		}
		if ($result['paused']['inboxSources'] > 0) {
			$output->writeln(sprintf('<comment>%d receipt inbox sources were switched off; enter their passwords and turn them on again.</comment>', $result['paused']['inboxSources']));
		}
		if ($result['paused']['reminders']) {
			$output->writeln('<comment>Automatic payment reminders were switched off; turn them on again in the reminder settings.</comment>');
		}
		foreach ($result['warnings'] as $warning) {
			$output->writeln('<comment>' . SafeText::of($warning) . '</comment>');
		}
		$output->writeln(sprintf('<info>Restored as company %d "%s": %d rows, %d files in %s.</info>', $result['companyId'], SafeText::of($result['name']), $result['rows'], $result['files'], SafeText::of($result['folder'])));
		return self::SUCCESS;
	}
}
