<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Vies;

use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Vies\ViesClient;
use PHPUnit\Framework\TestCase;

final class ViesClientTest extends TestCase {
	public function testSplit(): void {
		self::assertSame(['AT', 'U12345678'], ViesClient::split('ATU12345678'));
		self::assertSame(['DE', '123456789'], ViesClient::split('de 123 456 789'));
		self::assertSame(['EL', '123456789'], ViesClient::split('EL123456789'));
	}

	public function testSwissIdIsNotAnEuId(): void {
		$this->expectException(FinalizationException::class);
		ViesClient::split('CHE123456789');
	}

	public function testParseValid(): void {
		$result = ViesClient::parse([
			'isValid' => true, 'valid' => true, 'userError' => 'VALID', 'name' => 'Beispiel GmbH',
			'address' => "Hauptstraße 1\nAT-1010 Wien", 'requestIdentifier' => 'WAPIAAAAZ1234567', 'requestDate' => '2026-12-09T21:54:51.506Z',
		]);
		self::assertTrue($result['valid']);
		self::assertSame('Beispiel GmbH', $result['name']);
		self::assertSame('WAPIAAAAZ1234567', $result['requestId']);
	}

	public function testParseInvalidAndPlaceholders(): void {
		$result = ViesClient::parse(['valid' => false, 'userError' => 'INVALID', 'name' => '---', 'address' => '---', 'requestIdentifier' => '']);
		self::assertSame(['valid' => false, 'name' => null, 'address' => null, 'requestId' => null, 'requestDate' => null], $result);
	}

	public function testMemberStateUnavailable(): void {
		$this->expectException(FinalizationException::class);
		ViesClient::parse(['valid' => false, 'userError' => 'MS_UNAVAILABLE']);
	}

	public function testRequesterRejected(): void {
		$this->expectExceptionMessage('VIES answered: INVALID_REQUESTER_INFO');
		ViesClient::parse(['actionSucceed' => false, 'errorWrappers' => [['error' => 'INVALID_REQUESTER_INFO']]]);
	}
}
