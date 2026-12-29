<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Service\DocumentFinalizer;
use PHPUnit\Framework\TestCase;

final class CompanySnapshotTest extends TestCase {
	public function testAccountHolderIsIncludedOnlyWhenSet(): void {
		$company = new Company();
		$company->setName('Muster GmbH');
		self::assertArrayNotHasKey('account_holder', DocumentFinalizer::companySnapshot($company));

		$company->setAccountHolder('Anna Muster');
		self::assertSame('Anna Muster', DocumentFinalizer::companySnapshot($company)['account_holder']);
	}
}
