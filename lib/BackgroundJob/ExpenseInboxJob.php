<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BackgroundJob;

use OCA\Faktura\Db\InboxSource;
use OCA\Faktura\Db\InboxSourceMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;

/**
 * Checks the receipt inbox sources (mailboxes, folders) whose interval has
 * passed. Runs every 5 minutes; each source has its own interval. With
 * AJAX cron it only runs while someone uses Nextcloud, so system cron is
 * recommended (Administration settings > Basic settings). Each company has
 * a job of its own (CompanyJob).
 */
class ExpenseInboxJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private InboxSourceMapper $sources,
		private IJobList $jobs,
	) {
		parent::__construct($time);
		$this->setInterval(300);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		foreach (array_unique(array_map(static fn (InboxSource $s): int => $s->getCompanyId(), $this->sources->findEnabled())) as $companyId) {
			$this->jobs->add(CompanyJob::class, ['task' => CompanyJob::INBOX, 'companyId' => $companyId]);
		}
	}
}
