<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\BankSync;

use OCA\Faktura\Backup\BackupRestorer;
use OCA\Faktura\BankSync\BankSyncSettings;
use OCA\Faktura\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

final class BankSyncSettingsTest extends TestCase {
	public function testOffByDefaultWithAutoMatchOn(): void {
		$s = BankSyncSettings::fromJson(null);
		self::assertFalse($s['enabled']);
		self::assertTrue($s['autoMatch']);
		self::assertSame('enablebanking', $s['provider']);
	}

	public function testNormalize(): void {
		$s = BankSyncSettings::normalize(['enabled' => 'true', 'applicationId' => ' cf589be3-3755-465b-a8df-a90a16a31403 ', 'initialDays' => '30', 'other' => 1], []);
		self::assertSame(['enabled' => true, 'provider' => 'enablebanking', 'applicationId' => 'cf589be3-3755-465b-a8df-a90a16a31403', 'autoMatch' => true, 'initialDays' => 30], $s);
		// keys not sent keep their value
		self::assertFalse(BankSyncSettings::normalize(['enabled' => false], $s)['enabled']);
		self::assertSame(30, BankSyncSettings::normalize(['enabled' => false], $s)['initialDays']);
	}

	public function testErrors(): void {
		try {
			BankSyncSettings::normalize(['enabled' => true, 'applicationId' => '', 'initialDays' => 0, 'provider' => 'other'], []);
			self::fail('expected errors');
		} catch (ValidationException $e) {
			self::assertSame(['provider', 'applicationId', 'initialDays'], array_keys($e->errors));
		}
		$this->expectException(ValidationException::class);
		BankSyncSettings::normalize(['applicationId' => 'x"; drop'], []);
	}

	public function testRestoreSwitchesTheSyncOffAndMapsTheAccounts(): void {
		self::assertSame('{"enabled":false,"applicationId":"abc"}', BackupRestorer::disableBankSync('{"enabled":true,"applicationId":"abc"}'));
		self::assertNull(BackupRestorer::disableBankSync(null));
		$json = BackupRestorer::remapBankAccounts('[{"uid":"a","bankAccountId":5},{"uid":"b","bankAccountId":null},{"uid":"c","bankAccountId":9}]', [5 => 42]);
		self::assertSame([42, null, null], array_column(json_decode((string)$json, true), 'bankAccountId'));
	}
}
