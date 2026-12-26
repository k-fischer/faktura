<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Mime;

/**
 * Reads the attachments of a mail (RFC 2045–2047, 2183, 2231): walks
 * multipart bodies and forwarded messages (message/rfc822), decodes
 * base64 and quoted-printable, and decodes file names in any of the
 * usual encodings. Text and HTML bodies are not needed and skipped.
 */
final class MimeParser {
	private const MAX_DEPTH = 10;
	/** Anyone can send a mail to the inbox: made of millions of parts or header lines it would need gigabytes */
	private const MAX_PARTS = 1000;
	private const MAX_HEADER = 262144;

	/** @return list<Attachment> */
	public static function attachments(string $raw): array {
		$out = [];
		self::walk($raw, $out, 0);
		return $out;
	}

	/**
	 * Header fields by lower-case name, unfolded, not decoded.
	 *
	 * @return array<string, list<string>>
	 */
	public static function headers(string $raw): array {
		[$head] = self::split($raw);
		$head = (string)preg_replace('/\r?\n[ \t]+/', ' ', substr($head, 0, self::MAX_HEADER));
		$headers = [];
		foreach (preg_split('/\r?\n/', $head) ?: [] as $line) {
			$colon = strpos($line, ':');
			if ($colon === false || $colon === 0) {
				continue;
			}
			$headers[strtolower(trim(substr($line, 0, $colon)))][] = trim(substr($line, $colon + 1));
		}
		return $headers;
	}

	/** Decodes RFC 2047 encoded words ("=?UTF-8?B?…?=") to UTF-8. */
	public static function decodeHeader(string $value): string {
		if (!str_contains($value, '=?')) {
			return self::toUtf8($value, 'UTF-8');
		}
		// Whitespace between two encoded words is not part of the text
		$value = (string)preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value);
		$decoded = (string)preg_replace_callback('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/', static function (array $m): string {
			$charset = preg_replace('/\*.*$/', '', $m[1]) ?? 'UTF-8';
			$text = strtoupper($m[2]) === 'B'
				? (string)base64_decode($m[3])
				: quoted_printable_decode(str_replace('_', ' ', $m[3]));
			return self::toUtf8($text, $charset);
		}, $value);
		return self::toUtf8($decoded, 'UTF-8');
	}

	/**
	 * Value and parameters of a structured header such as Content-Type,
	 * with RFC 2231 continuations and charsets resolved.
	 *
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function parameters(string $header): array {
		$parts = self::splitParameters($header);
		$value = strtolower(trim(array_shift($parts) ?? ''));
		$raw = [];
		foreach ($parts as $part) {
			$eq = strpos($part, '=');
			if ($eq === false) {
				continue;
			}
			$name = strtolower(trim(substr($part, 0, $eq)));
			$v = trim(substr($part, $eq + 1));
			if (strlen($v) >= 2 && $v[0] === '"' && str_ends_with($v, '"')) {
				$v = (string)preg_replace('/\\\\(.)/s', '$1', substr($v, 1, -1));
			}
			$raw[$name] = $v;
		}
		// RFC 2231: name*0*=utf-8''a%20b; name*1*=c; or name*=utf-8''x
		$params = [];
		$continued = [];
		foreach ($raw as $name => $v) {
			if (preg_match('/^([^*]+)\*(\d+)(\*?)$/', $name, $m) === 1) {
				$continued[$m[1]][(int)$m[2]] = [$v, $m[3] === '*'];
			} elseif (str_ends_with($name, '*')) {
				$params[substr($name, 0, -1)] = self::decode2231($v, true);
			} else {
				$params[$name] = $v;
			}
		}
		foreach ($continued as $name => $pieces) {
			ksort($pieces);
			$charset = null;
			$text = '';
			foreach ($pieces as $i => [$piece, $encoded]) {
				if ($encoded && $i === array_key_first($pieces) && preg_match("/^([^']*)'[^']*'(.*)$/s", $piece, $m) === 1) {
					$charset = $m[1] ?: 'UTF-8';
					$piece = $m[2];
				}
				$text .= $encoded ? rawurldecode($piece) : $piece;
			}
			$params[$name] = self::toUtf8($text, $charset ?? 'UTF-8');
		}
		return [$value, $params];
	}

	/** @param list<Attachment> $out */
	private static function walk(string $raw, array &$out, int $depth): void {
		if ($depth > self::MAX_DEPTH) {
			return;
		}
		$headers = self::headers($raw);
		[, $body] = self::split($raw);
		unset($raw);
		[$type, $params] = self::parameters($headers['content-type'][0] ?? 'text/plain');
		[$disposition, $dispositionParams] = self::parameters($headers['content-disposition'][0] ?? '');
		$encoding = strtolower(trim($headers['content-transfer-encoding'][0] ?? '7bit'));

		$parts = null;
		if (str_starts_with($type, 'multipart/') && ($params['boundary'] ?? '') !== '') {
			$parts = self::multipartBodies($body, $params['boundary']);
		} elseif ($type === 'message/rfc822') {
			// A forwarded mail (inline or "forward as attachment"): look at its attachments
			$parts = [self::decodeBody($body, $encoding)];
		}
		if ($parts !== null) {
			// Nested parts are copies: drop each one before the next level makes its own
			unset($body);
			while ($parts !== []) {
				self::walk(array_shift($parts), $out, $depth + 1);
			}
			return;
		}
		$name = $dispositionParams['filename'] ?? $params['name'] ?? '';
		$name = $name !== '' ? self::decodeHeader($name) : '';
		$isAttachment = $disposition === 'attachment' || $name !== ''
			|| in_array($type, ['application/pdf', 'application/xml', 'text/xml'], true);
		if (!$isAttachment || ($type === 'text/plain' || $type === 'text/html') && $name === '') {
			return;
		}
		$out[] = new Attachment($name, $type, self::decodeBody($body, $encoding));
	}

	/** @return list<string> */
	private static function multipartBodies(string $body, string $boundary): array {
		$pattern = '/(?:\A|\r?\n)--' . preg_quote($boundary, '/') . '(--)?[ \t]*(?:\r?\n|\z)/';
		$parts = [];
		$start = null;
		$offset = 0;
		while (count($parts) < self::MAX_PARTS && preg_match($pattern, $body, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
			if ($start !== null) {
				$parts[] = substr($body, $start, $m[0][1] - $start);
			}
			if (($m[1][0] ?? '') === '--') {
				return $parts;
			}
			$start = $offset = $m[0][1] + strlen($m[0][0]);
		}
		if ($start !== null && count($parts) < self::MAX_PARTS) {
			$parts[] = substr($body, $start);
		}
		return $parts;
	}

	private static function decodeBody(string $body, string $encoding): string {
		return match ($encoding) {
			'base64' => (string)base64_decode((string)preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
			'quoted-printable' => quoted_printable_decode($body),
			default => $body,
		};
	}

	/** @return array{0: string, 1: string} header and body */
	private static function split(string $raw): array {
		if (preg_match('/\r?\n\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE) === 1) {
			return [substr($raw, 0, $m[0][1]), substr($raw, $m[0][1] + strlen($m[0][0]))];
		}
		return [$raw, ''];
	}

	/** @return list<string> value and "name=value" pairs, split at ; outside quotes */
	private static function splitParameters(string $header): array {
		$parts = [];
		$current = '';
		$quoted = false;
		$length = strlen($header);
		for ($i = 0; $i < $length; $i++) {
			$c = $header[$i];
			if ($c === '\\' && $quoted && $i + 1 < $length) {
				$current .= $c . $header[++$i];
				continue;
			}
			if ($c === '"') {
				$quoted = !$quoted;
			}
			if ($c === ';' && !$quoted) {
				$parts[] = $current;
				$current = '';
				continue;
			}
			$current .= $c;
		}
		$parts[] = $current;
		return $parts;
	}

	private static function decode2231(string $value, bool $withCharset): string {
		if ($withCharset && preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $m) === 1) {
			return self::toUtf8(rawurldecode($m[2]), $m[1] ?: 'UTF-8');
		}
		return rawurldecode($value);
	}

	private static function toUtf8(string $text, string $charset): string {
		$charset = strtoupper(trim($charset));
		if (in_array($charset, ['UTF-8', 'UTF8', 'US-ASCII', 'ASCII', ''], true)) {
			return mb_check_encoding($text, 'UTF-8') ? $text : (string)mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
		}
		if (in_array($charset, ['ISO-8859-1', 'LATIN1'], true)) {
			$charset = 'WINDOWS-1252';
		}
		try {
			$converted = @mb_convert_encoding($text, 'UTF-8', $charset);
		} catch (\ValueError) {
			$converted = false;
		}
		if (is_string($converted)) {
			return $converted;
		}
		$converted = function_exists('iconv') ? @iconv($charset, 'UTF-8//IGNORE', $text) : false;
		return is_string($converted) ? $converted : (string)mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
	}
}
