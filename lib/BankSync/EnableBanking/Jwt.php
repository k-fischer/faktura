<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync\EnableBanking;

use OCA\Faktura\BankSync\BankSyncException;

/**
 * Bearer token for the Enable Banking API: a JWT signed with RS256 using
 * the private key of the application (no library needed, openssl_sign()).
 *
 * Header: typ JWT, alg RS256, kid = application id.
 * Claims: iss "enablebanking.com", aud "api.enablebanking.com", iat, exp
 * (the API accepts at most 24 hours; we use one hour).
 */
final class Jwt {
	public const ISSUER = 'enablebanking.com';
	public const AUDIENCE = 'api.enablebanking.com';
	public const TTL = 3600;

	public static function create(string $applicationId, #[\SensitiveParameter] string $privateKeyPem, int $now, int $ttl = self::TTL): string {
		$key = openssl_pkey_get_private($privateKeyPem);
		if ($key === false) {
			throw new BankSyncException('The private key cannot be read. Upload the .pem file of the application again.', 'credentials');
		}
		$header = ['typ' => 'JWT', 'alg' => 'RS256', 'kid' => $applicationId];
		$claims = ['iss' => self::ISSUER, 'aud' => self::AUDIENCE, 'iat' => $now, 'exp' => $now + $ttl];
		$input = self::base64Url(json_encode($header, JSON_THROW_ON_ERROR)) . '.' . self::base64Url(json_encode($claims, JSON_THROW_ON_ERROR));
		$signature = '';
		if (!openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
			throw new BankSyncException('The request could not be signed with the private key.', 'credentials');
		}
		return $input . '.' . self::base64Url($signature);
	}

	/**
	 * Checks an uploaded key: PEM, RSA, at least 2048 bits.
	 *
	 * @return ?string error message, null if the key is fine
	 */
	public static function keyError(#[\SensitiveParameter] string $privateKeyPem): ?string {
		$key = openssl_pkey_get_private($privateKeyPem);
		if ($key === false) {
			return 'Not a private key in PEM format (-----BEGIN PRIVATE KEY-----)';
		}
		$details = openssl_pkey_get_details($key);
		if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
			return 'Enable Banking needs an RSA key';
		}
		if (($details['bits'] ?? 0) < 2048) {
			return 'The key is too short (at least 2048 bits)';
		}
		return null;
	}

	public static function base64Url(string $data): string {
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}
}
