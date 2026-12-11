<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mail;

/**
 * Builds an RFC 5322 message: plain UTF-8 text (quoted-printable) and
 * attachments (base64) as multipart/mixed. Used for the company's own SMTP
 * account; the same bytes are stored in its "Sent" folder.
 *
 * Bcc recipients are deliberately not written into the headers: they only
 * appear in the SMTP envelope.
 */
final class MimeMessage {
	/**
	 * @param array{address: string, name: string} $from
	 * @param ?array{address: string, name: string} $replyTo
	 * @param list<string> $to
	 * @param list<string> $cc
	 * @param list<array{name: string, content: string, mime: string}> $attachments
	 */
	public static function build(
		array $from,
		?array $replyTo,
		array $to,
		array $cc,
		string $subject,
		string $body,
		array $attachments,
		int $time,
		?string $boundary = null,
		?string $messageId = null,
	): string {
		$domain = substr((string)strrchr($from['address'], '@'), 1) ?: 'localhost';
		$messageId ??= bin2hex(random_bytes(16)) . '@' . $domain;
		$headers = [
			'Date: ' . gmdate('D, d M Y H:i:s', $time) . ' +0000',
			'From: ' . self::mailbox($from['address'], $from['name']),
		];
		if ($replyTo !== null && strcasecmp($replyTo['address'], $from['address']) !== 0) {
			$headers[] = 'Reply-To: ' . self::mailbox($replyTo['address'], $replyTo['name']);
		}
		$headers[] = 'To: ' . implode(', ', array_map(self::clean(...), $to));
		if ($cc !== []) {
			$headers[] = 'Cc: ' . implode(', ', array_map(self::clean(...), $cc));
		}
		$headers[] = 'Subject: ' . self::encodeHeader($subject, 9);
		$headers[] = 'Message-ID: <' . $messageId . '>';
		$headers[] = 'MIME-Version: 1.0';

		$text = "Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
			. quoted_printable_encode(self::crlf($body));
		if ($attachments === []) {
			return implode("\r\n", $headers) . "\r\n" . $text . "\r\n";
		}
		$boundary ??= '=_faktura_' . bin2hex(random_bytes(12));
		$parts = [$text];
		foreach ($attachments as $a) {
			$name = self::clean($a['name']);
			$parts[] = 'Content-Type: ' . self::clean($a['mime']) . '; name="' . self::paramValue($name) . "\"\r\n"
				. "Content-Transfer-Encoding: base64\r\n"
				. 'Content-Disposition: attachment; ' . self::filenameParam($name) . "\r\n\r\n"
				. rtrim(chunk_split(base64_encode($a['content']), 76, "\r\n"));
		}
		$headers[] = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';
		$out = implode("\r\n", $headers) . "\r\n\r\nThis is a multipart message in MIME format.\r\n";
		foreach ($parts as $part) {
			$out .= "\r\n--" . $boundary . "\r\n" . $part;
		}
		return $out . "\r\n--" . $boundary . "--\r\n";
	}

	/** "Name" <address>, the name encoded where needed. */
	public static function mailbox(string $address, string $name): string {
		$address = self::clean($address);
		$name = self::clean($name);
		if ($name === '') {
			return $address;
		}
		if (preg_match('/^[\x20-\x7E]*$/', $name) === 1) {
			return '"' . addcslashes($name, '"\\') . '" <' . $address . '>';
		}
		return self::encodeHeader($name, 6) . ' <' . $address . '>';
	}

	/**
	 * RFC 2047 encoded-words (base64), folded so no line exceeds 78
	 * characters. ASCII text stays as it is.
	 *
	 * @param int $used characters of the header line already taken ("Subject: ")
	 */
	public static function encodeHeader(string $value, int $used = 0): string {
		$value = self::clean($value);
		if (preg_match('/^[\x20-\x7E]*$/', $value) === 1 && strlen($value) + $used <= 78) {
			return $value;
		}
		// "=?utf-8?B?" + base64 + "?=": max. 39 bytes of text per word, so "Subject: " + word stays below 78
		$words = [];
		$chunk = '';
		foreach (mb_str_split($value) as $char) {
			if (strlen($chunk . $char) > 39) {
				$words[] = '=?utf-8?B?' . base64_encode($chunk) . '?=';
				$chunk = '';
			}
			$chunk .= $char;
		}
		if ($chunk !== '') {
			$words[] = '=?utf-8?B?' . base64_encode($chunk) . '?=';
		}
		return implode("\r\n ", $words);
	}

	/** No line breaks in header values: they would start a new header. */
	private static function clean(string $value): string {
		return trim(str_replace(["\r", "\n", "\0"], ' ', $value));
	}

	private static function crlf(string $text): string {
		return preg_replace('/\r\n|\r|\n/', "\r\n", $text) ?? $text;
	}

	private static function paramValue(string $value): string {
		return addcslashes(preg_match('/^[\x20-\x7E]*$/', $value) === 1 ? $value : self::encodeHeader($value), '"\\');
	}

	/** filename="..." for ASCII names, RFC 2231 filename*= for others. */
	private static function filenameParam(string $name): string {
		if (preg_match('/^[\x20-\x7E]*$/', $name) === 1) {
			return 'filename="' . addcslashes($name, '"\\') . '"';
		}
		return "filename*=utf-8''" . rawurlencode($name);
	}
}
