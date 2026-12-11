<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox;

use OCA\Faktura\Exception\ValidationException;

/**
 * Settings of a receipt inbox source: checks the input of the settings
 * form and fills in defaults. Two types:
 *
 * - imap: a mailbox. Rules decide which mails count, file types which
 *   attachments; afterwards a mail can be marked as read, flagged and/or
 *   moved to another folder.
 * - folder: a folder in the owner's Nextcloud files. New files become
 *   drafts; afterwards they can stay or be moved to a subfolder.
 */
final class InboxSettings {
	public const TYPES = ['imap', 'folder'];
	public const FILE_TYPES = ['pdf', 'xml', 'image'];
	public const SECURITY = ['ssl', 'starttls', 'none'];
	public const MAX_RULES = 30;

	/** Defaults of both types, then of each type. */
	private const COMMON = [
		'fileTypes' => ['pdf', 'xml'],
		'minImageKb' => 20,
		'skipDuplicateFiles' => true,
		'notify' => true,
	];

	private const IMAP = [
		'host' => '',
		'port' => 993,
		'security' => 'ssl',
		'verifyCertificate' => true,
		'username' => '',
		'mailbox' => 'INBOX',
		'onlyUnread' => false,
		'maxAgeDays' => 30,
		'maxMessageMb' => 25,
		'maxMessagesPerRun' => 50,
		'rules' => [],
		'markSeen' => true,
		'flag' => false,
		'moveTo' => '',
		'targetFolder' => '',
		'addNote' => true,
	];

	private const FOLDER = [
		'path' => '',
		'recursive' => false,
		'filenameFilter' => '',
		'afterImport' => 'keep',
		'moveTo' => 'Importiert',
		'maxFilesPerRun' => 50,
	];

	/** @return array<string, mixed> */
	public static function defaults(string $type): array {
		return self::COMMON + ($type === 'imap' ? self::IMAP : self::FOLDER);
	}

	/**
	 * Checked settings; unknown keys are dropped, missing ones get defaults.
	 *
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $current stored settings (for keys not sent)
	 * @return array<string, mixed>
	 * @throws ValidationException
	 */
	public static function normalize(string $type, array $input, array $current = []): array {
		$defaults = self::defaults($type);
		$s = [];
		foreach ($defaults as $key => $default) {
			$s[$key] = array_key_exists($key, $input) ? $input[$key] : ($current[$key] ?? $default);
		}
		$errors = [];

		$types = is_array($s['fileTypes']) ? array_values(array_intersect(self::FILE_TYPES, array_map('strval', $s['fileTypes']))) : [];
		if ($types === []) {
			$errors['fileTypes'] = 'Choose at least one file type';
		}
		$s['fileTypes'] = $types;
		$s['minImageKb'] = self::int($s['minImageKb'], 0, 10000, 'minImageKb', $errors);
		$s['skipDuplicateFiles'] = (bool)$s['skipDuplicateFiles'];
		$s['notify'] = (bool)$s['notify'];

		if ($type === 'imap') {
			$s['host'] = strtolower(trim((string)$s['host']));
			if ($s['host'] === '' || preg_match('/^[a-z0-9.\-]+$|^\[?[0-9a-f:.]+\]?$/', $s['host']) !== 1) {
				$errors['host'] = 'Enter the server name, e.g. imap.example.org';
			}
			$s['security'] = in_array($s['security'], self::SECURITY, true) ? $s['security'] : 'ssl';
			$s['port'] = self::int($s['port'], 1, 65535, 'port', $errors);
			$s['verifyCertificate'] = (bool)$s['verifyCertificate'];
			$s['username'] = trim((string)$s['username']);
			if ($s['username'] === '') {
				$errors['username'] = 'Required';
			}
			$s['mailbox'] = trim((string)$s['mailbox']) ?: 'INBOX';
			$s['onlyUnread'] = (bool)$s['onlyUnread'];
			$s['maxAgeDays'] = self::int($s['maxAgeDays'], 0, 3650, 'maxAgeDays', $errors);
			$s['maxMessageMb'] = self::int($s['maxMessageMb'], 1, 100, 'maxMessageMb', $errors);
			$s['maxMessagesPerRun'] = self::int($s['maxMessagesPerRun'], 1, 500, 'maxMessagesPerRun', $errors);
			$s['rules'] = self::rules($s['rules'], $errors);
			$s['markSeen'] = (bool)$s['markSeen'];
			$s['flag'] = (bool)$s['flag'];
			$s['moveTo'] = trim((string)$s['moveTo']);
			if ($s['moveTo'] !== '' && $s['moveTo'] === $s['mailbox']) {
				$errors['moveTo'] = 'Must differ from the checked folder';
			}
			$s['targetFolder'] = self::path((string)$s['targetFolder'], 'targetFolder', $errors, false);
			$s['addNote'] = (bool)$s['addNote'];
		} else {
			$s['path'] = self::path((string)$s['path'], 'path', $errors, true);
			$s['recursive'] = (bool)$s['recursive'];
			$s['filenameFilter'] = trim((string)$s['filenameFilter']);
			if (!InboxRules::isValidCondition($s['filenameFilter'])) {
				$errors['filenameFilter'] = 'Invalid regular expression';
			}
			$s['afterImport'] = in_array($s['afterImport'], ['keep', 'move'], true) ? $s['afterImport'] : 'keep';
			$s['moveTo'] = self::path((string)$s['moveTo'], 'moveTo', $errors, $s['afterImport'] === 'move');
			$s['maxFilesPerRun'] = self::int($s['maxFilesPerRun'], 1, 500, 'maxFilesPerRun', $errors);
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
		return $s;
	}

	/**
	 * @param array<string, string> $errors
	 * @return list<array<string, string>>
	 */
	private static function rules(mixed $rules, array &$errors): array {
		$out = [];
		foreach (is_array($rules) ? array_values($rules) : [] as $i => $rule) {
			if (!is_array($rule)) {
				continue;
			}
			$clean = [];
			foreach (InboxRules::FIELDS as $field) {
				$value = mb_substr(trim((string)($rule[$field] ?? '')), 0, 500);
				if (!InboxRules::isValidCondition($value)) {
					$errors['rules.' . $i . '.' . $field] = 'Invalid regular expression';
				}
				$clean[$field] = $value;
			}
			// Empty rows are dropped; a row with only "exclude" takes all other mails
			if (implode('', array_diff_key($clean, ['exclude' => true])) === '' && $clean['exclude'] === '') {
				continue;
			}
			$out[] = $clean;
		}
		if (count($out) > self::MAX_RULES) {
			$errors['rules'] = 'Too many rules';
		}
		return $out;
	}

	/** @param array<string, string> $errors */
	private static function int(mixed $value, int $min, int $max, string $key, array &$errors): int {
		if (!is_numeric($value) || (int)$value < $min || (int)$value > $max) {
			$errors[$key] = sprintf('Enter a number from %d to %d', $min, $max);
			return $min;
		}
		return (int)$value;
	}

	/**
	 * A path inside the user's files, without leading or trailing slash.
	 *
	 * @param array<string, string> $errors
	 */
	private static function path(string $path, string $key, array &$errors, bool $required): string {
		$path = trim(str_replace('\\', '/', $path), ' /');
		$path = (string)preg_replace('#/+#', '/', $path);
		if ($required && $path === '') {
			$errors[$key] = 'Required';
		}
		foreach (explode('/', $path) as $segment) {
			if ($segment === '..' || $segment === '.') {
				$errors[$key] = 'Invalid folder';
			}
		}
		return $path;
	}
}
