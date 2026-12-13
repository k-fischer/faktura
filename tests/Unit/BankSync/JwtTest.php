<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\BankSync;

use OCA\Faktura\BankSync\BankSyncException;
use OCA\Faktura\BankSync\EnableBanking\Jwt;
use PHPUnit\Framework\TestCase;

final class JwtTest extends TestCase {
	public static function key(int $bits = 2048): string {
		$key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($key);
		openssl_pkey_export($key, $pem);
		return $pem;
	}

	private static function decode(string $part): array {
		return json_decode(base64_decode(strtr($part, '-_', '+/')), true, 8, JSON_THROW_ON_ERROR);
	}

	public function testTokenIsSignedWithRs256AndHasTheRequiredClaims(): void {
		$pem = self::key();
		$token = Jwt::create('cf589be3-3755-465b-a8df-a90a16a31403', $pem, 1_800_000_000);
		$parts = explode('.', $token);
		self::assertCount(3, $parts);
		self::assertStringNotContainsString('=', $token);
		self::assertSame(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => 'cf589be3-3755-465b-a8df-a90a16a31403'], self::decode($parts[0]));
		self::assertSame(['iss' => 'enablebanking.com', 'aud' => 'api.enablebanking.com', 'iat' => 1_800_000_000, 'exp' => 1_800_003_600], self::decode($parts[1]));

		$public = openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'];
		$signature = base64_decode(strtr($parts[2], '-_', '+/'));
		self::assertSame(1, openssl_verify($parts[0] . '.' . $parts[1], $signature, $public, OPENSSL_ALGO_SHA256));
		// tampered claims do not verify
		self::assertSame(0, openssl_verify($parts[0] . '.' . Jwt::base64Url('{"iss":"x"}'), $signature, $public, OPENSSL_ALGO_SHA256));
	}

	public function testUnreadableKey(): void {
		$this->expectException(BankSyncException::class);
		Jwt::create('app', 'not a key', 1);
	}

	public function testKeyCheck(): void {
		self::assertNull(Jwt::keyError(self::key()));
		self::assertNotNull(Jwt::keyError('-----BEGIN PRIVATE KEY-----' . "\nabc\n" . '-----END PRIVATE KEY-----'));
		self::assertSame('The key is too short (at least 2048 bits)', Jwt::keyError(self::key(1024)));
		$ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		openssl_pkey_export($ec, $ecPem);
		self::assertSame('Enable Banking needs an RSA key', Jwt::keyError($ecPem));
	}
}
