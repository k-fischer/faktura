<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Command;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Service\MemberService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ faktura:archive-user <company-id> <user>: makes a user owner of a
 * company and holder of its file archive, e.g. after the previous holder's
 * account was deleted.
 */
class ArchiveUser extends Command {
	public function __construct(
		private MemberService $members,
		private CompanyMapper $companies,
		private IUserManager $users,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('faktura:archive-user')
			->setDescription('Makes a user owner of a company and stores its new invoices, receipts and backups in their files')
			->addArgument('company-id', InputArgument::REQUIRED, 'Id of the company')
			->addArgument('user', InputArgument::REQUIRED, 'Nextcloud user who takes over');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$user = $this->users->get((string)$input->getArgument('user'));
		if ($user === null) {
			$output->writeln('<error>Unknown user.</error>');
			return self::FAILURE;
		}
		try {
			$company = $this->companies->find((int)$input->getArgument('company-id'));
		} catch (DoesNotExistException) {
			$output->writeln('<error>Company not found.</error>');
			return self::FAILURE;
		}
		$this->members->appointArchiveUser((int)$company->getId(), $user->getUID());
		$output->writeln(sprintf('<info>%s is now owner of "%s" and holds its file archive. Files archived before stay where they are.</info>', SafeText::of($user->getUID()), SafeText::of($company->getName())));
		return self::SUCCESS;
	}
}
