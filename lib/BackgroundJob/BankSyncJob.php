<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BackgroundJob;

use OCA\Faktura\Service\BankSyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Automatic bank sync: runs every hour, syncs each active bank connection
 * once a day (BankSyncService::SYNC_EVERY), books clear payments and sends
 * the expiry reminders. Banks allow only a few requests a day without the
 * user, so it does not run more often.
 */
class BankSyncJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private BankSyncService $sync,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		$this->sync->runDue();
	}
}
