<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Exception;

use RuntimeException;

/**
 * A CSV file was uploaded but no column mapping is configured yet. Carries
 * the first rows so the UI can show the mapping editor right away.
 */
final class MappingRequiredException extends RuntimeException {
	/**
	 * @param list<list<string>> $preview first rows of the file (as read with the guessed delimiter)
	 */
	public function __construct(
		public readonly string $delimiter,
		public readonly array $preview,
	) {
		parent::__construct('Please assign the columns of this CSV file once.');
	}
}
