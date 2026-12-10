<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Exception;

use RuntimeException;

/** The user is not a member of the company or lacks the required role. */
final class ForbiddenException extends RuntimeException {
}
