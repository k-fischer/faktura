<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mail;

use OCA\Faktura\Inbox\Imap\ImapClient;
use OCA\Faktura\Inbox\Imap\ImapException;
use OCA\Faktura\Inbox\Imap\SocketStream;
use OCA\Faktura\Mail\Smtp\SmtpClient;
use OCA\Faktura\Mail\Smtp\SmtpException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\Security\IRemoteHostValidator;

/**
 * Sends through the company's own SMTP account and stores a copy in its
 * "Sent" folder by IMAP. Servers in local networks are refused unless the
 * admin allows them ('allow_local_remote_servers'), like every outgoing
 * connection of Nextcloud.
 */
class CompanyMailer {
	/** @var (callable(string, int, string, bool, string, string, string): SmtpClient)|null for tests */
	public $smtpFactory = null;
	/** @var (callable(string, int, string, bool, string, string): ImapClient)|null for tests */
	public $imapFactory = null;

	public function __construct(
		private IRemoteHostValidator $hosts,
		private ITimeFactory $time,
		private IConfig $config,
	) {
	}

	/**
	 * @param array<string, mixed> $settings normalized MailAccountSettings
	 * @param ?array{address: string, name: string} $replyTo
	 * @param list<string> $to
	 * @param list<string> $cc
	 * @param list<string> $bcc
	 * @param list<array{name: string, content: string, mime: string}> $attachments
	 * @return array{refused: list<string>, sentFolderError: ?string}
	 * @throws SmtpException
	 */
	public function send(array $settings, #[\SensitiveParameter] string $password, string $fromName, ?array $replyTo, array $to, array $cc, array $bcc, string $subject, string $body, array $attachments): array {
		$from = ['address' => (string)$settings['fromAddress'], 'name' => (string)$settings['fromName'] !== '' ? (string)$settings['fromName'] : $fromName];
		$message = MimeMessage::build($from, $replyTo, $to, $cc, $subject, $body, $attachments, $this->time->getTime());

		$smtp = $this->smtp($settings, $password);
		try {
			$refused = $smtp->send($from['address'], array_values(array_unique([...$to, ...$cc, ...$bcc])), $message);
		} finally {
			$smtp->quit();
		}

		$sentFolderError = null;
		if ($settings['saveSent']) {
			try {
				$this->storeSent($settings, $password, $message);
			} catch (ImapException $e) {
				$sentFolderError = $e->getMessage();
			}
		}
		return ['refused' => $refused, 'sentFolderError' => $sentFolderError];
	}

	/**
	 * Logs in to SMTP (and IMAP, if a copy is to be stored) without sending,
	 * so the settings form can tell what is wrong.
	 *
	 * @param array<string, mixed> $settings
	 * @return list<string> IMAP folders, empty without "save sent"
	 * @throws SmtpException|ImapException
	 */
	public function check(array $settings, #[\SensitiveParameter] string $password): array {
		$this->smtp($settings, $password)->quit();
		if (!$settings['saveSent']) {
			return [];
		}
		$imap = $this->imap($settings, $password);
		try {
			return $imap->listMailboxes();
		} finally {
			$imap->logout();
		}
	}

	/** @param array<string, mixed> $settings */
	private function storeSent(array $settings, #[\SensitiveParameter] string $password, string $message): void {
		$imap = $this->imap($settings, $password);
		try {
			$imap->append((string)$settings['sentFolder'], $message);
		} finally {
			$imap->logout();
		}
	}

	/** @param array<string, mixed> $settings */
	private function smtp(array $settings, #[\SensitiveParameter] string $password): SmtpClient {
		$host = trim((string)$settings['host'], '[]');
		try {
			$addresses = SocketStream::addresses($this->hosts, $host);
		} catch (ImapException $e) {
			throw new SmtpException($e->getMessage(), SmtpException::CONNECT, $e);
		}
		$factory = $this->smtpFactory ?? SmtpClient::connect(...);
		return $factory($host, (int)$settings['port'], (string)$settings['security'], (bool)$settings['verifyCertificate'], (string)$settings['username'], $password, $this->localName(), addresses: $addresses);
	}

	/** @param array<string, mixed> $settings */
	private function imap(array $settings, #[\SensitiveParameter] string $password): ImapClient {
		$host = trim((string)$settings['imapHost'], '[]');
		$addresses = SocketStream::addresses($this->hosts, $host);
		$factory = $this->imapFactory ?? ImapClient::connect(...);
		return $factory($host, (int)$settings['imapPort'], (string)$settings['imapSecurity'], (bool)$settings['verifyCertificate'], (string)$settings['username'], $password, addresses: $addresses);
	}

	/** Name for EHLO: the host name of this Nextcloud. */
	private function localName(): string {
		$host = parse_url((string)$this->config->getSystemValueString('overwrite.cli.url', ''), PHP_URL_HOST);
		return is_string($host) && preg_match('/^[a-z0-9.\-]+$/i', $host) === 1 ? $host : 'localhost';
	}
}
