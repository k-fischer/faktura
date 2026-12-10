<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Faktura\Service\CanonicalJson;
use PHPUnit\Framework\TestCase;

final class CanonicalJsonTest extends TestCase {
	public function testKeyOrderDoesNotMatter(): void {
		$a = ['b' => 1, 'a' => ['y' => 'ä', 'x' => null]];
		$b = ['a' => ['x' => null, 'y' => 'ä'], 'b' => 1];
		self::assertSame(CanonicalJson::encode($a), CanonicalJson::encode($b));
		self::assertSame('{"a":{"x":null,"y":"ä"},"b":1}', CanonicalJson::encode($a));
	}

	public function testListOrderMatters(): void {
		self::assertNotSame(CanonicalJson::hash([1, 2]), CanonicalJson::hash([2, 1]));
	}

	public function testFloatsAreRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		CanonicalJson::encode(['amount' => 1.5]);
	}
}
