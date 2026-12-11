<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mail;

use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;

/**
 * Whether Nextcloud can send e-mail at all.
 *
 * Nextcloud concept: the mail server is set up by an admin under
 * Administration settings > Basic settings > Email server and stored in
 * config.php (mail_smtpmode, mail_domain, ...). Nextcloud's own setup check
 * ("Email test") uses the same rules as below: without a mail domain and a
 * successful test mail the server counts as not configured.
 */
class MailServerStatus {
	public const OK = 'ok';
	/** settings were changed but the test mail failed or was not sent */
	public const UNVERIFIED = 'unverified';
	/** nothing configured yet */
	public const MISSING = 'missing';
	/** mail_smtpmode = null: sending is switched off on purpose */
	public const DISABLED = 'disabled';

	public function __construct(
		private IConfig $config,
		private IGroupManager $groups,
		private IURLGenerator $urls,
	) {
	}

	public function state(): string {
		if ($this->config->getSystemValueString('mail_smtpmode', 'smtp') === 'null') {
			return self::DISABLED;
		}
		$tested = $this->config->getAppValue('core', 'emailTestSuccessful', '');
		if ($tested === '' && $this->config->getSystemValueString('mail_domain', '') === '') {
			return self::MISSING;
		}
		return $tested === '0' ? self::UNVERIFIED : self::OK;
	}

	/** Sending cannot work in this state, so the UI blocks it. */
	public static function blocks(string $state): bool {
		return $state === self::MISSING || $state === self::DISABLED;
	}

	/**
	 * State for the UI; admins also get the link to the mail server settings.
	 *
	 * @return array{state: string, canConfigure: bool, settingsUrl: ?string}
	 */
	public function forUser(string $userId): array {
		$admin = $this->groups->isAdmin($userId);
		return [
			'state' => $this->state(),
			'canConfigure' => $admin,
			'settingsUrl' => $admin ? $this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'server']) . '#mail_general_settings' : null,
		];
	}
}
