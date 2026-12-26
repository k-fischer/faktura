<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BackgroundJob;

use OCA\Faktura\Db\CompanyMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;

/**
 * Automatic dunning: checked every hour, acts once a day per company from
 * the configured hour (see DunningAutoService). Each company has a job of
 * its own (CompanyJob).
 */
class DunningJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private CompanyMapper $companies,
		private IJobList $jobs,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		foreach ($this->companies->findAllIds() as $companyId) {
			$this->jobs->add(CompanyJob::class, ['task' => CompanyJob::DUNNING, 'companyId' => (int)$companyId]);
		}
	}
}
