<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mail;

use OCA\Faktura\Exception\ValidationException;

/**
 * Own sender account of a company (stored as JSON in
 * faktura_companies.mail_account): the SMTP server that sends invoices,
 * quotes and reminders, and optionally the IMAP server whose "Sent" folder
 * gets a copy. Both use the same user name and password, as almost every
 * mail provider does.
 */
final class MailAccountSettings {
	public const SECURITY = ['ssl', 'starttls', 'none'];

	/** Where the password is sent to and how; see sameConnection() */
	private const CONNECTION = ['host', 'port', 'security', 'verifyCertificate', 'username', 'imapHost', 'imapPort', 'imapSecurity'];

	private const DEFAULTS = [
		'enabled' => false,
		'host' => '',
		'port' => 587,
		'security' => 'starttls',
		'verifyCertificate' => true,
		'username' => '',
		'fromAddress' => '',
		'fromName' => '',
		'saveSent' => false,
		'imapHost' => '',
		'imapPort' => 993,
		'imapSecurity' => 'ssl',
		'sentFolder' => 'Sent',
	];

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return self::DEFAULTS;
	}

	/** @return array<string, mixed> */
	public static function fromJson(?string $json): array {
		$data = $json !== null && $json !== '' ? json_decode($json, true) : null;
		return array_replace(self::DEFAULTS, is_array($data) ? array_intersect_key($data, self::DEFAULTS) : []);
	}

	/**
	 * Checked settings; unknown keys are dropped, missing ones keep the
	 * stored value. A switched-off account is stored without checks, so a
	 * half-filled form can be kept.
	 *
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $current
	 * @return array<string, mixed>
	 * @throws ValidationException
	 */
	public static function normalize(array $input, array $current = []): array {
		$s = [];
		foreach (self::DEFAULTS as $key => $default) {
			$s[$key] = array_key_exists($key, $input) ? $input[$key] : ($current[$key] ?? $default);
		}
		$errors = [];
		$s['enabled'] = (bool)$s['enabled'];
		$s['host'] = self::host((string)$s['host']);
		$s['security'] = in_array($s['security'], self::SECURITY, true) ? $s['security'] : 'starttls';
		$s['port'] = self::port($s['port'], 'port', $errors);
		$s['verifyCertificate'] = (bool)$s['verifyCertificate'];
		$s['username'] = trim((string)$s['username']);
		$s['fromAddress'] = trim((string)$s['fromAddress']);
		$s['fromName'] = mb_substr(trim(str_replace(["\r", "\n"], ' ', (string)$s['fromName'])), 0, 100);
		$s['saveSent'] = (bool)$s['saveSent'];
		$s['imapHost'] = self::host((string)$s['imapHost']);
		$s['imapSecurity'] = in_array($s['imapSecurity'], self::SECURITY, true) ? $s['imapSecurity'] : 'ssl';
		$s['imapPort'] = self::port($s['imapPort'], 'imapPort', $errors);
		$s['sentFolder'] = trim((string)$s['sentFolder']) ?: 'Sent';

		if ($s['enabled']) {
			if (!self::validHost($s['host'])) {
				$errors['host'] = 'Enter the server name, e.g. smtp.example.org';
			}
			if ($s['username'] === '') {
				$errors['username'] = 'Required';
			}
			if (!self::validAddress($s['fromAddress'])) {
				$errors['fromAddress'] = 'Invalid e-mail address';
			}
			if ($s['saveSent'] && !self::validHost($s['imapHost'])) {
				$errors['imapHost'] = 'Enter the server name, e.g. imap.example.org';
			}
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
		return $s;
	}

	/**
	 * Whether a stored password may be used with changed settings. If not,
	 * it has to be entered again: otherwise any owner could have the password
	 * of another one sent to a server of their own.
	 *
	 * @param array<string, mixed> $a normalized
	 * @param array<string, mixed> $b normalized
	 */
	public static function sameConnection(array $a, array $b): bool {
		foreach (self::CONNECTION as $key) {
			if ($a[$key] !== $b[$key]) {
				return false;
			}
		}
		return true;
	}

	public static function validAddress(string $address): bool {
		return filter_var($address, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n<>,;]/', $address);
	}

	private static function host(string $host): string {
		return strtolower(trim($host));
	}

	private static function validHost(string $host): bool {
		return $host !== '' && preg_match('/^[a-z0-9.\-]+$|^\[?[0-9a-f:.]+\]?$/', $host) === 1;
	}

	/** @param array<string, string> $errors */
	private static function port(mixed $value, string $field, array &$errors): int {
		$port = filter_var($value, FILTER_VALIDATE_INT);
		if ($port === false || $port < 1 || $port > 65535) {
			$errors[$field] = 'Enter a port between 1 and 65535';
			return (int)self::DEFAULTS[$field];
		}
		return $port;
	}
}
