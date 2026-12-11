<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Mime;

/** The headers the inbox rules look at, decoded to UTF-8. */
final class MailHeaders {
	public function __construct(
		public readonly string $from,
		/** To, Cc and Delivered-To, for rules on the receiving address (e.g. an alias) */
		public readonly string $to,
		public readonly string $subject,
		public readonly string $messageId,
		public readonly ?\DateTimeImmutable $date,
	) {
	}

	public static function fromRaw(string $raw): self {
		$h = MimeParser::headers($raw);
		$date = null;
		if (($h['date'][0] ?? '') !== '') {
			try {
				$date = new \DateTimeImmutable(preg_replace('/\s*\(.*\)\s*$/', '', $h['date'][0]) ?? '');
			} catch (\Exception) {
				$date = null;
			}
		}
		return new self(
			MimeParser::decodeHeader(implode(', ', $h['from'] ?? [])),
			MimeParser::decodeHeader(implode(', ', array_merge($h['to'] ?? [], $h['cc'] ?? [], $h['delivered-to'] ?? []))),
			MimeParser::decodeHeader($h['subject'][0] ?? ''),
			trim($h['message-id'][0] ?? ''),
			$date,
		);
	}

	/** The sender's address alone, e.g. for notes. */
	public function fromAddress(): string {
		if (preg_match('/<([^>]+)>/', $this->from, $m) === 1) {
			return trim($m[1]);
		}
		return trim($this->from);
	}
}
