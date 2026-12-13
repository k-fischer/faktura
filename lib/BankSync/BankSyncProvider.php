<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync;

/**
 * A service that reads bank accounts under PSD2 (account information
 * service) on behalf of the user. The flow is the same for all of them:
 *
 * 1. institutions(): the banks the user can choose from
 * 2. startAuthorization(): a URL where the user logs in at the bank and
 *    gives consent; the bank sends the browser back to the redirect URL
 *    with a code
 * 3. completeAuthorization(): turns the code into a session with the
 *    accounts the user shared
 * 4. transactions(): booked transactions of an account, as long as the
 *    consent is valid (usually up to 180 days)
 *
 * @psalm-type Institution = array{name: string, country: string, logo: ?string, psuTypes: list<string>, maxConsentDays: int, beta: bool, bic: ?string}
 */
interface BankSyncProvider {
	/** Short id stored with each connection, e.g. "enablebanking". At most 16 characters. */
	public function id(): string;

	/** Name shown to the user. */
	public function name(): string;

	/**
	 * Details of the application the credentials belong to, to check the
	 * settings: name, environment, active, redirectUrls.
	 *
	 * @return array{name: string, environment: ?string, active: ?bool, redirectUrls: list<string>}
	 * @throws BankSyncException
	 */
	public function application(ProviderCredentials $credentials): array;

	/**
	 * @return list<array{name: string, country: string, logo: ?string, psuTypes: list<string>, maxConsentDays: int, beta: bool, bic: ?string}>
	 * @throws BankSyncException
	 */
	public function institutions(ProviderCredentials $credentials, string $country): array;

	/**
	 * @param string $psuType business or personal
	 * @param int $validUntil unix time the consent should last until
	 * @return string URL to send the user's browser to
	 * @throws BankSyncException
	 */
	public function startAuthorization(ProviderCredentials $credentials, string $institution, string $country, string $psuType, string $redirectUrl, string $state, int $validUntil, string $language = 'de'): string;

	/** @throws BankSyncException */
	public function completeAuthorization(ProviderCredentials $credentials, string $code): ProviderSession;

	/**
	 * Booked transactions from $dateFrom (Y-m-d, inclusive) until today.
	 *
	 * @param ?string $accountIban own IBAN, stored with the transactions
	 * @throws BankSyncException
	 */
	public function transactions(ProviderCredentials $credentials, string $sessionId, string $accountUid, ?string $accountIban, string $dateFrom, ?PsuContext $psu = null): TransactionPage;

	/**
	 * Ends the session at the provider (and, where possible, the consent at
	 * the bank).
	 *
	 * @throws BankSyncException
	 */
	public function deleteSession(ProviderCredentials $credentials, string $sessionId): void;
}
