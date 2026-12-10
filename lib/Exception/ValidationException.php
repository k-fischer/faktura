<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Exception;

use RuntimeException;

/** Invalid user input; carries one message per field. */
final class ValidationException extends RuntimeException {
	/** @param array<string, string> $errors field => message */
	public function __construct(
		public readonly array $errors,
	) {
		parent::__construct('Invalid input: ' . implode(', ', array_keys($errors)));
	}
}
