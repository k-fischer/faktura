<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Inbox;

use OCA\Faktura\Inbox\InboxRules;
use OCA\Faktura\Inbox\Mime\MailHeaders;
use PHPUnit\Framework\TestCase;

final class InboxRulesTest extends TestCase {
	private static function mail(string $from, string $subject, string $to = 'me@example.org'): MailHeaders {
		return new MailHeaders($from, $to, $subject, '<id>', null);
	}

	public function testNoRulesTakeEverything(): void {
		$rules = new InboxRules([]);
		self::assertTrue($rules->matchesMail(self::mail('a@b.c', 'Hallo')));
		self::assertTrue($rules->acceptsAttachment(self::mail('a@b.c', 'Hallo'), 'x.pdf'));
	}

	public function testAnyRuleWithAllConditions(): void {
		$rules = new InboxRules([
			['from' => 'billing@shop.example', 'subject' => 'rechnung', 'exclude' => 'Mahnung'],
			['to' => 'belege@', 'filename' => '/^(RE|INV)[-_ ]?\d+/'],
		]);
		self::assertTrue($rules->matchesMail(self::mail('Shop <Billing@Shop.example>', 'Ihre RECHNUNG 12')));
		self::assertFalse($rules->matchesMail(self::mail('Shop <billing@shop.example>', '1. Mahnung zur Rechnung 12')));
		self::assertFalse($rules->matchesMail(self::mail('other@x.example', 'Rechnung')));
		// Second rule: alias address, only matching file names
		$alias = self::mail('x@y.example', 'Hi', 'belege@me.example');
		self::assertTrue($rules->matchesMail($alias));
		self::assertTrue($rules->acceptsAttachment($alias, 'RE-2026-001.pdf'));
		self::assertFalse($rules->acceptsAttachment($alias, 'AGB.pdf'));
	}

	public function testRegexValidation(): void {
		self::assertTrue(InboxRules::isValidCondition('/^a+$/'));
		self::assertTrue(InboxRules::isValidCondition('plain (text'));
		self::assertFalse(InboxRules::isValidCondition('/(unclosed/'));
	}
}
