<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\InboxSource;
use OCA\Faktura\Db\InboxSourceMapper;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Inbox\Imap\ImapException;
use OCA\Faktura\Mail\CompanyMailer;
use OCA\Faktura\Mail\MailAccountSettings;
use OCA\Faktura\Mail\Smtp\SmtpException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\ICrypto;

/**
 * The company's own sender account (docs/mail.md). Only owners see and
 * change it; every member who may send documents sends through it.
 *
 * Nextcloud concept: ICrypto encrypts with the instance secret from
 * config.php, so the password in the database is useless without it. It is
 * never sent back to the browser.
 */
class MailAccountService {
	use TTransactional;

	public function __construct(
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private CompanyMailer $mailer,
		private ICrypto $crypto,
		private IUserManager $users,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private InboxSourceMapper $inboxSources,
	) {
	}

	/** @return array<string, mixed> settings + hasPassword */
	public function get(string $userId, int $companyId): array {
		$this->access->requireOwner($userId, $companyId);
		return $this->view($this->companies->find($companyId));
	}

	/**
	 * @param array<string, mixed> $input settings and, to change it, password
	 * @return array<string, mixed>
	 */
	public function save(string $userId, int $companyId, #[\SensitiveParameter] array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$password = is_string($input['password'] ?? null) ? $input['password'] : '';
		// The password of a receipt inbox mailbox, copied encrypted as it is
		$secret = $password !== '' ? $this->crypto->encrypt($password) : $this->inboxSecret($userId, $companyId, $input['passwordFromInbox'] ?? null);

		return $this->atomic(function () use ($userId, $companyId, $input, $secret): array {
			$this->audit->lock($companyId);
			$company = $this->companies->find($companyId);
			$current = MailAccountSettings::fromJson($company->getMailAccount());
			$settings = MailAccountSettings::normalize($input, $current);
			if ($secret === null) {
				if (($company->getMailSecret() ?? '') !== '') {
					self::requireSameConnection($settings, $current);
				} elseif ($settings['enabled']) {
					throw new ValidationException(['password' => 'Required']);
				}
			}
			$company->setMailAccount(json_encode($settings, JSON_THROW_ON_ERROR));
			if ($secret !== null) {
				$company->setMailSecret($secret);
			}
			$company->setUpdatedAt($this->time->getTime());
			$this->companies->update($company);
			$changes = array_keys(array_diff_assoc(array_map('json_encode', $settings), array_map('json_encode', $current)));
			$this->audit->record($companyId, $userId, 'company', $companyId, 'mail_account', [
				'enabled' => $settings['enabled'], 'changed' => $changes, 'passwordChanged' => $secret !== null,
			]);
			return $this->view($company);
		}, $this->db);
	}

	/**
	 * Tries the settings from the form (not yet saved) and sends a test
	 * e-mail to the company address or, without one, to the user.
	 *
	 * @param array<string, mixed> $input settings and password (empty: the stored one)
	 * @return array{ok: bool, kind: ?string, message: ?string, sentTo: ?string, folders: list<string>, sentFolderError: ?string, folderCreated?: bool}
	 */
	public function test(string $userId, int $companyId, #[\SensitiveParameter] array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		$current = MailAccountSettings::fromJson($company->getMailAccount());
		$settings = MailAccountSettings::normalize(['enabled' => true] + $input, $current);
		$fromInbox = $this->inboxSecret($userId, $companyId, $input['passwordFromInbox'] ?? null);
		$entered = is_string($input['password'] ?? null) ? $input['password'] : '';
		$password = match (true) {
			$entered !== '' => $entered,
			$fromInbox !== null => $this->decrypt($fromInbox),
			default => $this->password($company),
		};
		if ($password === '') {
			throw new ValidationException(['password' => 'Required']);
		}
		if ($entered === '' && $fromInbox === null) {
			self::requireSameConnection($settings, $current);
		}
		$to = $company->getEmail() ?: $this->users->get($userId)?->getEMailAddress() ?: $settings['fromAddress'];
		try {
			$folders = $this->mailer->check($settings, $password);
			// A missing folder is created when the copy is stored; the form says so
			$folderCreated = $settings['saveSent'] && !in_array($settings['sentFolder'], $folders, true);
			$result = $this->mailer->send($settings, $password, $company->getName(), null, [$to], [], [], 'Faktura: Test-E-Mail', 'Diese Test-E-Mail hat Faktura über das Absenderkonto von ' . $company->getName() . " gesendet.\nRechnungen, Angebote und Mahnungen werden auf demselben Weg verschickt.\n", []);
		} catch (SmtpException|ImapException $e) {
			return ['ok' => false, 'kind' => ($e instanceof ImapException ? 'imap_' : '') . $e->kind(), 'message' => $e->getMessage(), 'sentTo' => null, 'folders' => [], 'sentFolderError' => null];
		}
		return ['ok' => true, 'kind' => null, 'message' => null, 'sentTo' => $to, 'folders' => $folders, 'sentFolderError' => $result['sentFolderError'], 'folderCreated' => $folderCreated && $result['sentFolderError'] === null];
	}

	/**
	 * Settings and password of the company's account, or null when it sends
	 * through the mail server of Nextcloud.
	 *
	 * @return ?array{settings: array<string, mixed>, password: string}
	 */
	public function account(Company $company): ?array {
		$settings = MailAccountSettings::fromJson($company->getMailAccount());
		if (!$settings['enabled']) {
			return null;
		}
		return ['settings' => $settings, 'password' => $this->password($company)];
	}

	public static function enabled(Company $company): bool {
		return (bool)MailAccountSettings::fromJson($company->getMailAccount())['enabled'];
	}

	/** @return array<string, mixed> */
	private function view(Company $company): array {
		return MailAccountSettings::fromJson($company->getMailAccount()) + ['hasPassword' => ($company->getMailSecret() ?? '') !== ''];
	}

	/**
	 * Encrypted password of a receipt inbox mailbox. Like the inbox itself,
	 * only the user who set up the mailbox may use it.
	 */
	private function inboxSecret(string $userId, int $companyId, mixed $sourceId): ?string {
		if (!is_numeric($sourceId)) {
			return null;
		}
		/** @var InboxSource $source */
		$source = $this->inboxSources->findInCompany($companyId, (int)$sourceId);
		if ($source->getUserId() !== $userId) {
			throw new ForbiddenException('Only the user who set up this mailbox can use its password');
		}
		$secret = $source->getSecret();
		return $source->getType() === 'imap' && $secret !== null && $secret !== '' ? $secret : null;
	}

	/**
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed> $current
	 */
	private static function requireSameConnection(array $settings, array $current): void {
		if (!MailAccountSettings::sameConnection($settings, $current)) {
			throw new ValidationException(['password' => 'Enter the password again: server, encryption or user name have changed']);
		}
	}

	private function password(Company $company): string {
		$secret = $company->getMailSecret();
		return $secret === null || $secret === '' ? '' : $this->decrypt($secret);
	}

	private function decrypt(string $secret): string {
		try {
			return $this->crypto->decrypt($secret);
		} catch (\Exception) {
			throw new ValidationException(['password' => 'The stored password cannot be decrypted (was the instance secret changed?). Enter it again.']);
		}
	}
}
