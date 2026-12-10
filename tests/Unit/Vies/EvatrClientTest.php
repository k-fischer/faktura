<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Vies;

use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Vies\EvatrClient;
use PHPUnit\Framework\TestCase;

final class EvatrClientTest extends TestCase {
	public function testQualifiedValid(): void {
		$r = EvatrClient::parse([
			'id' => 'abc-123', 'anfrageZeitpunkt' => '2026-12-09T22:50:00.000+01:00', 'status' => 'evatr-0000',
			'ergFirmenname' => 'A', 'ergStrasse' => 'B', 'ergPlz' => 'A', 'ergOrt' => 'D',
		]);
		self::assertTrue($r['valid']);
		self::assertSame('abc-123', $r['requestId']);
		self::assertSame(['name' => 'A', 'street' => 'B', 'postalCode' => 'A', 'city' => 'D'], $r['qualified']);
	}

	public function testNotValidAnymore(): void {
		$r = EvatrClient::parse(['status' => 'evatr-2006', 'anfrageZeitpunkt' => 'x', 'gueltigAb' => '2020-01-01', 'gueltigBis' => '2025-06-30']);
		self::assertFalse($r['valid']);
		self::assertSame('2025-06-30', $r['validTo']);
		self::assertSame(['name' => null, 'street' => null, 'postalCode' => null, 'city' => null], $r['qualified']);
	}

	public function testInputError(): void {
		try {
			EvatrClient::parse(['status' => 'evatr-0006', 'anfrageZeitpunkt' => 'x']);
			self::fail('expected exception');
		} catch (FinalizationException $e) {
			self::assertSame('vies_input', $e->reason);
			self::assertStringContainsString('German VAT IDs', $e->getMessage());
		}
	}

	public function testServiceDown(): void {
		$this->expectException(FinalizationException::class);
		EvatrClient::parse(['status' => 'evatr-0011']);
	}
}
