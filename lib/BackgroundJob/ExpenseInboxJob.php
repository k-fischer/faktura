<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BackgroundJob;

use OCA\Faktura\Service\InboxService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Checks the receipt inbox sources (mailboxes, folders) whose interval has
 * passed. Runs every 5 minutes; each source has its own interval. With
 * AJAX cron it only runs while someone uses Nextcloud, so system cron is
 * recommended (Administration settings > Basic settings).
 */
class ExpenseInboxJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private InboxService $inbox,
	) {
		parent::__construct($time);
		$this->setInterval(300);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		$this->inbox->runDue();
	}
}
