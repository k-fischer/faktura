<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use OCA\Faktura\Db\Customer;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Validation\Validator;
use PHPUnit\Framework\TestCase;

final class CustomerBankAccountsTest extends TestCase {
	public function testNormalizesAndDropsEmptyRowsAndDuplicates(): void {
		$v = new Validator([]);
		$list = CustomerService::bankAccounts([
			['holder' => ' Beispiel GmbH ', 'iban' => 'at02 2050 3021 0102 3600', 'bic' => ''],
			['holder' => '', 'iban' => '', 'bic' => ''],
			['iban' => 'AT022050302101023600'],
		], $v);
		self::assertSame([], $v->errors());
		self::assertSame([['holder' => 'Beispiel GmbH', 'iban' => 'AT022050302101023600', 'bic' => null]], $list);
	}

	public function testReportsErrorsPerRow(): void {
		$v = new Validator([]);
		CustomerService::bankAccounts([
			['holder' => 'A', 'iban' => 'AT022050302101023600'],
			['holder' => 'B', 'iban' => 'AT00 1234'],
			['holder' => 'C'],
		], $v);
		self::assertSame(['bankAccounts.1.iban' => 'Invalid IBAN', 'bankAccounts.2.iban' => 'Required'], $v->errors());
	}

	public function testRejectsNonLists(): void {
		$v = new Validator([]);
		self::assertSame([], CustomerService::bankAccounts('AT02', $v));
		self::assertArrayHasKey('bankAccounts', $v->errors());
	}

	public function testRemembersANewAccountOnce(): void {
		$c = new Customer();
		self::assertSame([], $c->getBankAccountList());
		self::assertTrue(CustomerService::rememberBankAccount($c, 'AT022050302101023600', 'Beispiel GmbH', null));
		self::assertFalse(CustomerService::rememberBankAccount($c, 'AT022050302101023600', 'Other', null));
		self::assertSame([['holder' => 'Beispiel GmbH', 'iban' => 'AT022050302101023600', 'bic' => null]], $c->jsonSerialize()['bankAccounts']);
	}
}
