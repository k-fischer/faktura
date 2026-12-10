<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\Exception\ForbiddenException;

/**
 * Needs a `private IUserSession $session` property in the controller.
 * Routes without #[PublicPage] are only reachable when logged in, so a
 * missing user is a programming error rather than a normal case.
 */
trait CurrentUser {
	protected function userId(): string {
		return $this->session->getUser()?->getUID() ?? throw new ForbiddenException('Not logged in');
	}
}
