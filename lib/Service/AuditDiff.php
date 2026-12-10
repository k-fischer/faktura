<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

/**
 * Field-level diff of two serialized entities for the audit log, so master
 * data changes (bank account, VAT ID, address) stay traceable.
 */
final class AuditDiff {
	private const IGNORED = ['id', 'createdAt', 'updatedAt'];

	/**
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 * @return array<string, array{0: mixed, 1: mixed}> field => [old, new]
	 */
	public static function changes(array $before, array $after): array {
		$changes = [];
		foreach ($after as $field => $value) {
			if (in_array($field, self::IGNORED, true)) {
				continue;
			}
			$old = $before[$field] ?? null;
			if ($old !== $value) {
				$changes[$field] = [$old, $value];
			}
		}
		ksort($changes);
		return $changes;
	}
}
