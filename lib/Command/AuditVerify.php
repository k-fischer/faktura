<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Command;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Service\AuditAnchorService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ faktura:audit:verify [company-id] [--anchor]
 *
 * Nextcloud concept: occ commands are Symfony console commands registered
 * in appinfo/info.xml.
 */
class AuditVerify extends Command {
	public function __construct(
		private CompanyMapper $companies,
		private AuditAnchorService $anchors,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('faktura:audit:verify')
			->setDescription('Checks the hash chain of the audit log and the anchor files in the archive')
			->addArgument('company-id', InputArgument::OPTIONAL, 'Only this company')
			->addOption('anchor', null, InputOption::VALUE_NONE, 'Write a new anchor file first');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = $input->getArgument('company-id');
		$ids = $id !== null ? [(int)$id] : $this->companies->findAllIds();
		$ok = true;
		foreach ($ids as $companyId) {
			if ($input->getOption('anchor')) {
				$this->anchors->anchor($companyId);
			}
			$result = $this->anchors->verify($companyId);
			$name = $this->companies->find($companyId)->getName();
			if ($result['brokenEntry'] === null && $result['mismatches'] === []) {
				$output->writeln(sprintf('<info>%d %s: chain intact, %d anchor file(s) match</info>', $companyId, $name, $result['anchors']));
				continue;
			}
			$ok = false;
			if ($result['brokenEntry'] !== null) {
				$output->writeln(sprintf('<error>%d %s: chain broken at entry %d</error>', $companyId, $name, $result['brokenEntry']));
			}
			foreach ($result['mismatches'] as $mismatch) {
				$output->writeln(sprintf('<error>%d %s: %s</error>', $companyId, $name, $mismatch));
			}
		}
		return $ok ? self::SUCCESS : self::FAILURE;
	}
}
