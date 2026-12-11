<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Mail;

use OCA\Faktura\Mail\MailServerStatus;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailServerStatusTest extends TestCase {
	/** @return array<string, array{string, string, string, string}> */
	public static function states(): array {
		return [
			'fresh install' => ['smtp', '', '', MailServerStatus::MISSING],
			'switched off' => ['null', 'example.com', '1', MailServerStatus::DISABLED],
			'tested' => ['smtp', 'example.com', '1', MailServerStatus::OK],
			'set via occ, never tested' => ['smtp', 'example.com', '', MailServerStatus::OK],
			'test failed' => ['smtp', 'example.com', '0', MailServerStatus::UNVERIFIED],
		];
	}

	#[DataProvider('states')]
	public function testState(string $mode, string $domain, string $tested, string $expected): void {
		self::assertSame($expected, $this->make($mode, $domain, $tested, false)->state());
	}

	public function testOnlyAdminsGetTheSettingsLink(): void {
		self::assertSame(
			['state' => 'missing', 'canConfigure' => true, 'settingsUrl' => '/settings/admin/server#mail_general_settings'],
			$this->make('smtp', '', '', true)->forUser('admin'),
		);
		self::assertNull($this->make('smtp', '', '', false)->forUser('alice')['settingsUrl']);
	}

	public function testBlocks(): void {
		self::assertTrue(MailServerStatus::blocks(MailServerStatus::MISSING));
		self::assertTrue(MailServerStatus::blocks(MailServerStatus::DISABLED));
		self::assertFalse(MailServerStatus::blocks(MailServerStatus::UNVERIFIED));
		self::assertFalse(MailServerStatus::blocks(MailServerStatus::OK));
	}

	private function make(string $mode, string $domain, string $tested, bool $admin): MailServerStatus {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(fn (string $key, string $default) => match ($key) {
			'mail_smtpmode' => $mode,
			'mail_domain' => $domain,
			default => $default,
		});
		$config->method('getAppValue')->willReturnCallback(fn (string $app, string $key, string $default) => $app === 'core' && $key === 'emailTestSuccessful' ? $tested : $default);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($admin);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRoute')->willReturn('/settings/admin/server');
		return new MailServerStatus($config, $groups, $urls);
	}
}
