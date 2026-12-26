<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Backup;

use OCA\Faktura\Backup\BackupSettings;
use OCA\Faktura\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

final class BackupSettingsTest extends TestCase {
	public function testDefaultsAndUnknownKeys(): void {
		self::assertSame(BackupSettings::defaults(), BackupSettings::fromJson(null));
		self::assertSame(BackupSettings::defaults(), BackupSettings::fromJson('{"evil": 1}'));
		self::assertSame('daily', BackupSettings::fromJson('{"interval": "daily"}')['interval']);
		// From a restored backup: only the valid values count
		self::assertSame(['enabled' => true, 'interval' => 'weekly', 'folder' => '', 'keep' => 3],
			BackupSettings::fromJson('{"enabled": true, "interval": [], "folder": "../x", "keep": 3}'));
	}

	public function testNormalizeKeepsCurrentValues(): void {
		$current = ['enabled' => true, 'interval' => 'monthly', 'folder' => 'A', 'keep' => 5];
		self::assertSame(['enabled' => true, 'interval' => 'monthly', 'folder' => 'A/B', 'keep' => 5],
			BackupSettings::normalize(['folder' => ' /A//B/ '], $current));
		self::assertSame(0, BackupSettings::normalize(['keep' => '0'])['keep']);
		self::assertFalse(BackupSettings::normalize(['enabled' => 'false'])['enabled']);
	}

	public function testRejectsInvalidValues(): void {
		try {
			BackupSettings::normalize(['enabled' => 'maybe', 'interval' => 'hourly', 'keep' => -1, 'folder' => 'a/../b']);
			self::fail('accepted');
		} catch (ValidationException $e) {
			self::assertSame(['enabled', 'interval', 'keep', 'folder'], array_keys($e->errors));
		}
	}

	public function testTargetFolder(): void {
		self::assertSame('Faktura/Sicherungen', BackupSettings::targetFolder(['folder' => ''], '/Faktura/'));
		self::assertSame('Backup', BackupSettings::targetFolder(['folder' => 'Backup'], 'Faktura'));
	}

	public function testIsDue(): void {
		$now = 1_800_000_000;
		$on = ['enabled' => true, 'interval' => 'daily'];
		self::assertFalse(BackupSettings::isDue(['enabled' => false] + $on, [], $now));
		self::assertTrue(BackupSettings::isDue($on, [], $now));
		self::assertFalse(BackupSettings::isDue($on, ['lastSuccessAt' => $now - 3600], $now));
		// Half an hour of slack for the hourly job
		self::assertTrue(BackupSettings::isDue($on, ['lastSuccessAt' => $now - 86400 + 1200], $now));
		// After a failure: wait 6 hours
		self::assertFalse(BackupSettings::isDue($on, ['lastSuccessAt' => $now - 3 * 86400, 'lastRunAt' => $now - 3600, 'lastError' => 'x'], $now));
		self::assertTrue(BackupSettings::isDue($on, ['lastSuccessAt' => $now - 3 * 86400, 'lastRunAt' => $now - 7 * 3600, 'lastError' => 'x'], $now));
	}
}
