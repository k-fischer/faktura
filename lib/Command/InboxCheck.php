<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Command;

use OCA\Faktura\Service\InboxService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** occ faktura:inbox:check [source-id]: checks receipt inbox sources now. */
class InboxCheck extends Command {
	public function __construct(
		private InboxService $inbox,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('faktura:inbox:check')
			->setDescription('Checks the receipt inbox sources (mailboxes, folders) now, including paused ones')
			->addArgument('source-id', InputArgument::OPTIONAL, 'Only this source');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = $input->getArgument('source-id');
		$runs = $this->inbox->checkAll($id !== null ? (int)$id : null);
		if ($runs === []) {
			$output->writeln('No receipt inbox sources found.');
			return self::SUCCESS;
		}
		$failed = false;
		foreach ($runs as $run) {
			if ($run['error'] !== null) {
				$failed = true;
				$output->writeln(sprintf('<error>%d %s: %s</error>', $run['id'], SafeText::of($run['name']), SafeText::of($run['error'])));
				continue;
			}
			$r = $run['result'] ?? [];
			$output->writeln(sprintf('<info>%d %s: %d checked, %d imported, %d duplicates, %d failed%s</info>',
				$run['id'], SafeText::of($run['name']), $r['checked'] ?? 0, $r['imported'] ?? 0, $r['duplicates'] ?? 0, $r['failed'] ?? 0,
				($r['more'] ?? false) ? ', more waiting' : ''));
		}
		return $failed ? self::FAILURE : self::SUCCESS;
	}
}
