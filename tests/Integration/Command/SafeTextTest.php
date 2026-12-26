<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Command;

use OCA\Faktura\Command\SafeText;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;

class SafeTextTest extends TestCase {
	public function testNothingReachesTheTerminalButText(): void {
		self::assertSame('Müller & Söhne', SafeText::of('Müller & Söhne'));
		self::assertSame('a [2Jb c', SafeText::of("a\x1b[2Jb\r\nc"));
		self::assertSame('<info>ok</info>', (new OutputFormatter(true))->format(SafeText::of('<info>ok</info>')), 'shown as it is');
		self::assertStringNotContainsString("\x9b", SafeText::of("a\x9b2J"));
		self::assertSame('', SafeText::of(['x']));
		self::assertSame('7', SafeText::of(7));
	}
}
