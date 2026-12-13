<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

use OCA\Faktura\Exception\ValidationException;

/**
 * Settings of the automatic bank sync of a company (stored as JSON in
 * faktura_companies.bank_sync_settings; the private key separately and
 * encrypted in bank_sync_secret).
 *
 * - enabled:       connections are synced (off by default)
 * - provider:      bank data provider, only "enablebanking" so far
 * - applicationId: id of the company's application at the provider
 * - autoMatch:     payments that clearly belong to an open invoice are
 *                  booked automatically (AutoBookPolicy)
 * - initialDays:   how far back the first sync of an account reads
 */
final class BankSyncSettings {
	public const MAX_INITIAL_DAYS = 730;

	private const DEFAULTS = [
		'enabled' => false,
		'provider' => 'enablebanking',
		'applicationId' => '',
		'autoMatch' => true,
		'initialDays' => 90,
	];

	/** @return array{enabled: bool, provider: string, applicationId: string, autoMatch: bool, initialDays: int} */
	public static function defaults(): array {
		return self::DEFAULTS;
	}

	/** @return array{enabled: bool, provider: string, applicationId: string, autoMatch: bool, initialDays: int} */
	public static function fromJson(?string $json): array {
		$data = $json !== null && $json !== '' ? json_decode($json, true) : null;
		/** @var array{enabled: bool, provider: string, applicationId: string, autoMatch: bool, initialDays: int} */
		return array_replace(self::DEFAULTS, is_array($data) ? array_intersect_key($data, self::DEFAULTS) : []);
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $current
	 * @param list<string> $providers known provider ids
	 * @return array{enabled: bool, provider: string, applicationId: string, autoMatch: bool, initialDays: int}
	 * @throws ValidationException
	 */
	public static function normalize(array $input, array $current, array $providers = ['enablebanking']): array {
		$s = array_replace(self::DEFAULTS, array_intersect_key($current, self::DEFAULTS), array_intersect_key($input, self::DEFAULTS));
		$errors = [];
		foreach (['enabled', 'autoMatch'] as $key) {
			$value = filter_var($s[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			if ($value === null) {
				$errors[$key] = 'Invalid value';
			}
			$s[$key] = (bool)$value;
		}
		$s['provider'] = (string)$s['provider'];
		if (!in_array($s['provider'], $providers, true)) {
			$errors['provider'] = 'Invalid value';
		}
		$s['applicationId'] = trim((string)$s['applicationId']);
		if ($s['applicationId'] !== '' && preg_match('/^[A-Za-z0-9\-]{8,64}$/', $s['applicationId']) !== 1) {
			$errors['applicationId'] = 'Enter the application ID from the Enable Banking control panel';
		}
		if ($s['enabled'] && $s['applicationId'] === '') {
			$errors['applicationId'] = 'Required';
		}
		$days = $s['initialDays'];
		if (!is_numeric($days) || (int)$days < 1 || (int)$days > self::MAX_INITIAL_DAYS) {
			$errors['initialDays'] = sprintf('Enter a number from %d to %d', 1, self::MAX_INITIAL_DAYS);
		} else {
			$s['initialDays'] = (int)$days;
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
		/** @var array{enabled: bool, provider: string, applicationId: string, autoMatch: bool, initialDays: int} */
		return $s;
	}
}
