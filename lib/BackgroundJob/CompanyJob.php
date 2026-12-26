<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BackgroundJob;

use OCA\Faktura\Service\DunningAutoService;
use OCA\Faktura\Service\InboxService;
use OCA\Faktura\Service\RecurringService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Work of one company, queued by RecurringInvoiceJob, DunningJob and
 * ExpenseInboxJob. When a template or a received file needs too much memory
 * or time, PHP ends the whole process and nothing can catch that. With a job
 * of its own for every company the others are not affected.
 */
class CompanyJob extends QueuedJob {
	public const RECURRING = 'recurring';
	public const DUNNING = 'dunning';
	public const INBOX = 'inbox';

	public function __construct(
		ITimeFactory $time,
		private RecurringService $recurring,
		private DunningAutoService $dunning,
		private InboxService $inbox,
	) {
		parent::__construct($time);
	}

	/** @param array{task: string, companyId: int} $argument */
	protected function run($argument): void {
		match ($argument['task']) {
			self::RECURRING => $this->recurring->runDue(companyId: $argument['companyId']),
			self::DUNNING => $this->dunning->runAll($argument['companyId']),
			self::INBOX => $this->inbox->runDue($argument['companyId']),
		};
	}
}
