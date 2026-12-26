<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Command;

use OCA\Faktura\Service\BackupService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** occ faktura:backup:run [company-id]: writes backup exports now. */
class BackupRun extends Command {
	public function __construct(
		private BackupService $backups,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('faktura:backup:run')
			->setDescription('Writes a backup export now: of one company, or of every company with automatic backups turned on')
			->addArgument('company-id', InputArgument::OPTIONAL, 'Only this company (also when its automatic backup is off)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = $input->getArgument('company-id');
		$runs = $this->backups->runAll($id !== null ? (int)$id : null);
		if ($runs === []) {
			$output->writeln($id !== null ? 'Company not found.' : 'No company has automatic backups turned on.');
			return $id !== null ? self::FAILURE : self::SUCCESS;
		}
		$failed = false;
		foreach ($runs as $run) {
			if ($run['error'] !== null) {
				$failed = true;
				$output->writeln(sprintf('<error>%d %s: %s</error>', $run['id'], SafeText::of($run['name']), SafeText::of($run['error'])));
			} else {
				$output->writeln(sprintf('<info>%d %s: %s (%s bytes)</info>', $run['id'], SafeText::of($run['name']), SafeText::of($run['file']), number_format((int)$run['size'], 0, '.', ' ')));
			}
		}
		return $failed ? self::FAILURE : self::SUCCESS;
	}
}
