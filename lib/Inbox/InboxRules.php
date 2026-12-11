<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox;

use OCA\Faktura\Inbox\Mime\MailHeaders;

/**
 * Which mails and attachments of a mailbox become expense drafts.
 *
 * A source has a list of rules; a mail is taken when ANY rule matches, and
 * a rule matches when ALL its filled conditions match. No rules: every
 * mail is taken. Conditions are case-insensitive "contains" texts; a text
 * written as /…/ is a regular expression. "exclude" rejects a mail whose
 * sender or subject contains it (e.g. "Mahnung").
 */
final class InboxRules {
	public const FIELDS = ['from', 'to', 'subject', 'filename', 'exclude'];

	/** @param list<array<string, string>> $rules */
	public function __construct(
		private array $rules,
	) {
	}

	public function matchesMail(MailHeaders $mail): bool {
		return $this->rules === [] || $this->matchingRules($mail) !== [];
	}

	/** Whether an attachment of a (matching) mail is taken: its name is checked against the matching rules. */
	public function acceptsAttachment(MailHeaders $mail, string $fileName): bool {
		if ($this->rules === []) {
			return true;
		}
		foreach ($this->matchingRules($mail) as $rule) {
			if (self::matches($rule['filename'] ?? '', $fileName)) {
				return true;
			}
		}
		return false;
	}

	/** File name filter of a folder source: same syntax, empty = all. */
	public static function matches(string $condition, string $value): bool {
		$condition = trim($condition);
		if ($condition === '') {
			return true;
		}
		if (self::isRegex($condition)) {
			return @preg_match($condition . 'iu', $value) === 1;
		}
		return mb_stripos($value, $condition) !== false;
	}

	/** Validation: a regular expression must compile. */
	public static function isValidCondition(string $condition): bool {
		$condition = trim($condition);
		return !self::isRegex($condition) || @preg_match($condition . 'iu', '') !== false;
	}

	/** @return list<array<string, string>> */
	private function matchingRules(MailHeaders $mail): array {
		$out = [];
		foreach ($this->rules as $rule) {
			$exclude = trim($rule['exclude'] ?? '');
			if ($exclude !== '' && (self::matches($exclude, $mail->subject) || self::matches($exclude, $mail->from))) {
				continue;
			}
			if (self::matches($rule['from'] ?? '', $mail->from)
				&& self::matches($rule['to'] ?? '', $mail->to)
				&& self::matches($rule['subject'] ?? '', $mail->subject)) {
				$out[] = $rule;
			}
		}
		return $out;
	}

	private static function isRegex(string $condition): bool {
		return strlen($condition) >= 3 && $condition[0] === '/' && str_ends_with($condition, '/');
	}
}
