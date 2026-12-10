<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

use InvalidArgumentException;

/**
 * A direct debit cannot be written to a SEPA file. The message names the
 * offending item (by end-to-end id) so the user can fix the master data.
 */
class SepaValidationException extends InvalidArgumentException {
}
