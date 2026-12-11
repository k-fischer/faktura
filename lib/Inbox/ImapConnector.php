<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox;

use OCA\Faktura\Inbox\Imap\ImapClient;
use OCA\Faktura\Inbox\Imap\ImapException;
use OCP\Security\IRemoteHostValidator;

/**
 * Opens IMAP connections for the inbox. Hosts in local networks are
 * refused unless the admin allows them ('allow_local_remote_servers' in
 * config.php), as Nextcloud does for all outgoing connections: otherwise
 * any company owner could probe the server's internal network.
 */
class ImapConnector {
	public function __construct(
		private IRemoteHostValidator $hosts,
	) {
	}

	/** @param array<string, mixed> $settings normalized IMAP settings */
	public function connect(array $settings, string $password): ImapClient {
		$host = trim((string)$settings['host'], '[]');
		if (!$this->hosts->isValid($host)) {
			throw new ImapException(sprintf('The server %s is in a local network; the Nextcloud admin has to allow local servers first.', $host), ImapException::CONNECT);
		}
		return ImapClient::connect($host, (int)$settings['port'], (string)$settings['security'], (bool)$settings['verifyCertificate'], (string)$settings['username'], $password);
	}
}
