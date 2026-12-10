<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Vies;

use OCA\Faktura\Exception\FinalizationException;
use OCP\Http\Client\IClientService;
use OCP\IConfig;

/**
 * Client for the eVatR REST interface of the German Federal Central Tax
 * Office (BZSt): confirmation of a foreign EU VAT ID for German businesses
 * (§ 18e UStG). With name and city it is a qualified confirmation, where the
 * BZSt compares the data with the registry of the other member state.
 */
class EvatrClient {
	public const URL = 'https://api.evatr.vies.bzst.de/app/v1/abfrage';

	/** Status codes meaning "the requested VAT ID is valid now" */
	private const VALID = ['evatr-0000', 'evatr-0003', 'evatr-2008'];
	/** Status codes meaning "answered, but not valid now" */
	private const INVALID = ['evatr-2001', 'evatr-2002', 'evatr-2006'];

	public function __construct(
		private IClientService $clients,
		private IConfig $config,
	) {
	}

	/**
	 * @param array{name?: ?string, street?: ?string, postalCode?: ?string, city?: ?string} $holder
	 * @return array{valid: bool, status: string, requestId: ?string, requestDate: ?string, validFrom: ?string, validTo: ?string,
	 *               qualified: array{name: ?string, street: ?string, postalCode: ?string, city: ?string}}
	 * @throws FinalizationException reason "vies_unavailable" or "vies_input"
	 */
	public function check(string $requesterVatId, string $vatId, array $holder = []): array {
		if (!$this->config->getSystemValueBool('has_internet_connection', true)) {
			throw new FinalizationException('vies_unavailable', 'This Nextcloud has no internet connection (has_internet_connection = false).');
		}
		$body = [
			'anfragendeUstid' => implode('', ViesClient::split($requesterVatId)),
			'angefragteUstid' => implode('', ViesClient::split($vatId)),
		];
		$name = trim((string)($holder['name'] ?? ''));
		$city = trim((string)($holder['city'] ?? ''));
		if ($name !== '' && $city !== '') {
			$body += ['firmenname' => $name, 'ort' => $city, 'plz' => trim((string)($holder['postalCode'] ?? '')), 'strasse' => trim((string)($holder['street'] ?? ''))];
		}
		try {
			$response = $this->clients->newClient()->post(self::URL, [
				'json' => $body,
				'timeout' => 20,
				'http_errors' => false,
				'headers' => ['Accept' => 'application/json'],
			]);
			$data = json_decode((string)$response->getBody(), true, 16, JSON_THROW_ON_ERROR);
		} catch (\Throwable $e) {
			throw new FinalizationException('vies_unavailable', 'BZSt (eVatR) could not be reached: ' . $e->getMessage());
		}
		return self::parse(is_array($data) ? $data : []);
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array{valid: bool, status: string, requestId: ?string, requestDate: ?string, validFrom: ?string, validTo: ?string,
	 *               qualified: array{name: ?string, street: ?string, postalCode: ?string, city: ?string}}
	 */
	public static function parse(array $data): array {
		$status = (string)($data['status'] ?? '');
		if (!in_array($status, [...self::VALID, ...self::INVALID], true)) {
			$input = in_array($status, ['evatr-0004', 'evatr-0005', 'evatr-0006', 'evatr-0012', 'evatr-2003', 'evatr-2005'], true);
			throw new FinalizationException($input ? 'vies_input' : 'vies_unavailable', 'BZSt (eVatR) answered: ' . ($status !== '' ? $status . ' ' . self::message($status) : 'unexpected response'));
		}
		$str = static fn ($v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;
		// A = matches, B = does not match, C = not requested, D = not provided by the member state
		$code = static fn ($v): ?string => is_string($v) && in_array($v, ['A', 'B', 'C', 'D'], true) ? $v : null;
		return [
			'valid' => in_array($status, self::VALID, true),
			'status' => $status,
			'requestId' => $str($data['id'] ?? null),
			'requestDate' => $str($data['anfrageZeitpunkt'] ?? null),
			'validFrom' => $str($data['gueltigAb'] ?? null),
			'validTo' => $str($data['gueltigBis'] ?? null),
			'qualified' => [
				'name' => $code($data['ergFirmenname'] ?? null),
				'street' => $code($data['ergStrasse'] ?? null),
				'postalCode' => $code($data['ergPlz'] ?? null),
				'city' => $code($data['ergOrt'] ?? null),
			],
		];
	}

	/** Short English text for the status codes users are likely to see. */
	public static function message(string $status): string {
		return [
			'evatr-0004' => 'your own German VAT ID is malformed',
			'evatr-0005' => 'the VAT ID is malformed',
			'evatr-0006' => 'German VAT IDs cannot be confirmed by the BZSt',
			'evatr-0008' => 'too many qualified requests, try again later',
			'evatr-0012' => 'the VAT ID is malformed',
			'evatr-2003' => 'unknown country code',
			'evatr-2005' => 'your own German VAT ID is not valid',
		][$status] ?? 'the service is not available at the moment';
	}
}
