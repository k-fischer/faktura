<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Command;

use OCA\Faktura\Backup\BackupVerifier;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ faktura:backup:verify <zip>: checks a backup file on the server's
 * disk (e.g. one copied out of the data directory or restored by Borg).
 */
class BackupVerify extends Command {
	protected function configure(): void {
		$this->setName('faktura:backup:verify')
			->setDescription('Checks a Faktura backup ZIP (checksums, row counts) on the local disk')
			->addArgument('file', InputArgument::REQUIRED, 'Path of the ZIP file');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$path = (string)$input->getArgument('file');
		if (!is_file($path) || !is_readable($path)) {
			$output->writeln('<error>File not found or not readable.</error>');
			return self::FAILURE;
		}
		$r = BackupVerifier::verify($path);
		if ($r['company'] !== null) {
			$output->writeln(sprintf('Company %s (%s), created %s with Faktura %s, format %d',
				SafeText::of($r['company']['name'] ?? ''), SafeText::of($r['company']['id'] ?? ''), SafeText::of($r['createdAt']), SafeText::of($r['appVersion']), (int)$r['formatVersion']));
			$output->writeln(sprintf('%d entries, %d rows, %d files', $r['entries'], $r['rows'], $r['files']));
		}
		foreach ($r['warnings'] as $warning) {
			$output->writeln('<comment>' . SafeText::of($warning) . '</comment>');
		}
		foreach ($r['errors'] as $error) {
			$output->writeln('<error>' . SafeText::of($error) . '</error>');
		}
		$output->writeln($r['ok'] ? '<info>Backup is complete and intact.</info>' : '<error>Backup is damaged or incomplete.</error>');
		return $r['ok'] ? self::SUCCESS : self::FAILURE;
	}
}
