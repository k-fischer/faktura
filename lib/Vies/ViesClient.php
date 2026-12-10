<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Vies;

use OCA\Faktura\Exception\FinalizationException;
use OCP\Http\Client\IClientService;
use OCP\IConfig;

/**
 * Client for the European Commission's VIES REST service.
 *
 * With the requester's own VAT ID the answer includes a consultation number
 * (requestIdentifier), which serves as evidence of the check (AT: "Stufe 2",
 * DE: "qualifizierte Bestätigungsabfrage" is a separate BZSt service).
 */
class ViesClient {
	public const URL = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';

	public function __construct(
		private IClientService $clients,
		private IConfig $config,
	) {
	}

	/**
	 * @return array{valid: bool, name: ?string, address: ?string, requestId: ?string, requestDate: ?string, requesterRejected: bool}
	 * @throws FinalizationException reason "vies_unavailable" or "vies_input"
	 */
	public function check(string $vatId, ?string $requesterVatId): array {
		try {
			return $this->request($vatId, $requesterVatId) + ['requesterRejected' => false];
		} catch (FinalizationException $e) {
			// The company's own VAT ID is not accepted (e.g. not registered for
			// intra-EU trade): check without it, there is no consultation number then
			if ($requesterVatId === null || $e->getMessage() !== 'VIES answered: INVALID_REQUESTER_INFO') {
				throw $e;
			}
			return $this->request($vatId, null) + ['requesterRejected' => true];
		}
	}

	/**
	 * @return array{valid: bool, name: ?string, address: ?string, requestId: ?string, requestDate: ?string}
	 */
	private function request(string $vatId, ?string $requesterVatId): array {
		if (!$this->config->getSystemValueBool('has_internet_connection', true)) {
			throw new FinalizationException('vies_unavailable', 'This Nextcloud has no internet connection (has_internet_connection = false).');
		}
		[$country, $number] = self::split($vatId);
		$body = ['countryCode' => $country, 'vatNumber' => $number];
		if ($requesterVatId !== null && $requesterVatId !== '') {
			[$body['requesterMemberStateCode'], $body['requesterNumber']] = self::split($requesterVatId);
		}
		try {
			$response = $this->clients->newClient()->post(self::URL, [
				'json' => $body,
				'timeout' => 20,
				'headers' => ['Accept' => 'application/json'],
			]);
			$data = json_decode((string)$response->getBody(), true, 16, JSON_THROW_ON_ERROR);
		} catch (\Throwable $e) {
			throw new FinalizationException('vies_unavailable', 'VIES could not be reached: ' . $e->getMessage());
		}
		return self::parse(is_array($data) ? $data : []);
	}

	/**
	 * VIES uses "EL" for Greece; our VAT IDs already carry that prefix.
	 *
	 * @return array{string, string}
	 */
	public static function split(string $vatId): array {
		$vatId = strtoupper(preg_replace('/[\s.\-]/', '', $vatId) ?? '');
		if (preg_match('/^([A-Z]{2})([0-9A-Z+*]{2,12})$/', $vatId, $m) !== 1 || $m[1] === 'CH') {
			throw new FinalizationException('vies_input', 'Not an EU VAT ID: ' . $vatId);
		}
		return [$m[1], $m[2]];
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array{valid: bool, name: ?string, address: ?string, requestId: ?string, requestDate: ?string}
	 */
	public static function parse(array $data): array {
		$error = (string)($data['userError'] ?? $data['errorWrappers'][0]['error'] ?? '');
		if (!array_key_exists('valid', $data) || !in_array($error, ['VALID', 'INVALID', ''], true)) {
			// e.g. MS_UNAVAILABLE, TIMEOUT, SERVICE_UNAVAILABLE, MS_MAX_CONCURRENT_REQ
			throw new FinalizationException('vies_unavailable', 'VIES answered: ' . ($error !== '' ? $error : 'unexpected response'));
		}
		$clean = static fn ($v): ?string => is_string($v) && trim($v) !== '' && trim($v) !== '---' ? trim($v) : null;
		return [
			'valid' => $data['valid'] === true,
			'name' => $clean($data['name'] ?? null),
			'address' => $clean($data['address'] ?? null),
			'requestId' => $clean($data['requestIdentifier'] ?? null),
			'requestDate' => $clean($data['requestDate'] ?? null),
		];
	}
}
