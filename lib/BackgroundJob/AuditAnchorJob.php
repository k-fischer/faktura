<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BackgroundJob;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Service\AuditAnchorService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Writes the latest audit hash of every company into its archive, daily. */
class AuditAnchorJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private CompanyMapper $companies,
		private AuditAnchorService $anchors,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
	}

	protected function run($argument): void {
		foreach ($this->companies->findAllIds() as $companyId) {
			try {
				$this->anchors->anchor($companyId);
			} catch (\Throwable $e) {
				$this->logger->warning('Could not anchor the audit log of company ' . $companyId, ['exception' => $e]);
			}
		}
	}
}
