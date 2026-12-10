<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BackgroundJob;

use OCA\Faktura\Service\RecurringService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Creates due recurring invoices.
 *
 * Nextcloud concept: background jobs registered in appinfo/info.xml are run
 * by the instance's cron (system cron, webcron or AJAX, see Administration
 * settings > Basic settings). A TimedJob runs at most once per interval.
 */
class RecurringInvoiceJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private RecurringService $recurring,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		$this->recurring->runDue();
	}
}
