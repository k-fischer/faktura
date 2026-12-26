<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCP\IDBConnection;

/** A MySQL without utf8mb4 refuses emojis: text from mails and receipts must not fail because of them. */
class StorableText {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @template T
	 * @param T $value text, or a list with texts in it
	 * @return T
	 */
	public function of(mixed $value): mixed {
		if ($this->db->supports4ByteText()) {
			return $value;
		}
		return match (true) {
			is_string($value) => (string)preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', mb_scrub($value, 'UTF-8')),
			is_array($value) => array_map($this->of(...), $value),
			default => $value,
		};
	}
}
