<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Mail;

use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Mail\MailAccountSettings;
use PHPUnit\Framework\TestCase;

final class MailAccountSettingsTest extends TestCase {
	public function testDisabledAccountIsStoredWithoutChecks(): void {
		$s = MailAccountSettings::normalize(['host' => ' SMTP.Example.ORG ', 'unknown' => 1]);
		$this->assertFalse($s['enabled']);
		$this->assertSame('smtp.example.org', $s['host']);
		$this->assertArrayNotHasKey('unknown', $s);
	}

	public function testEnabledAccountNeedsServerUserAndSender(): void {
		try {
			MailAccountSettings::normalize(['enabled' => true, 'fromAddress' => "a@example.org\r\nBcc: x", 'saveSent' => true, 'port' => 0]);
			$this->fail('expected validation errors');
		} catch (ValidationException $e) {
			$this->assertEqualsCanonicalizing(['host', 'username', 'fromAddress', 'imapHost', 'port'], array_keys($e->errors));
		}
	}

	public function testKeepsStoredValues(): void {
		$current = MailAccountSettings::normalize(['host' => 'smtp.example.org', 'username' => 'u', 'fromAddress' => 'office@example.org']);
		$s = MailAccountSettings::normalize(['enabled' => true], $current);
		$this->assertSame('smtp.example.org', $s['host']);
		$this->assertSame(587, $s['port']);
		$this->assertSame('starttls', $s['security']);
		$this->assertSame($s, MailAccountSettings::fromJson(json_encode($s)));
	}
}
