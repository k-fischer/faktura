<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Imap;

/**
 * Splits one IMAP response (literals already inline as "{n}\r\n<n bytes>")
 * into tokens: atoms and strings become PHP strings, NIL becomes null and
 * parenthesised lists become arrays. Atoms keep "[…]" sections whole, so
 * "BODY[HEADER.FIELDS (FROM)]" is one token.
 */
final class ResponseParser {
	private int $pos = 0;

	private function __construct(
		private string $input,
	) {
	}

	/** @return list<mixed> */
	public static function parse(string $response): array {
		$parser = new self(rtrim($response, "\r\n"));
		return $parser->items(false);
	}

	/** @return list<mixed> */
	private function items(bool $inList): array {
		$items = [];
		$length = strlen($this->input);
		while ($this->pos < $length) {
			$c = $this->input[$this->pos];
			if ($c === ' ' || $c === "\r" || $c === "\n") {
				$this->pos++;
			} elseif ($c === '(') {
				$this->pos++;
				$items[] = $this->items(true);
			} elseif ($c === ')') {
				$this->pos++;
				if ($inList) {
					return $items;
				}
			} elseif ($c === '"') {
				$items[] = $this->quoted();
			} elseif ($c === '{' && preg_match('/\G\{(\d+)\+?\}\r\n/', $this->input, $m, 0, $this->pos) === 1) {
				$this->pos += strlen($m[0]);
				$items[] = substr($this->input, $this->pos, (int)$m[1]);
				$this->pos += (int)$m[1];
			} else {
				$atom = $this->atom();
				$items[] = strtoupper($atom) === 'NIL' ? null : $atom;
			}
		}
		return $items;
	}

	private function quoted(): string {
		$out = '';
		$length = strlen($this->input);
		for ($this->pos++; $this->pos < $length; $this->pos++) {
			$c = $this->input[$this->pos];
			if ($c === '\\' && $this->pos + 1 < $length) {
				$out .= $this->input[++$this->pos];
			} elseif ($c === '"') {
				$this->pos++;
				return $out;
			} else {
				$out .= $c;
			}
		}
		return $out;
	}

	private function atom(): string {
		$start = $this->pos;
		$length = strlen($this->input);
		$depth = 0;
		while ($this->pos < $length) {
			$c = $this->input[$this->pos];
			if ($c === '[') {
				$depth++;
			} elseif ($c === ']') {
				$depth--;
			} elseif ($depth <= 0 && ($c === ' ' || $c === '(' || $c === ')' || $c === "\r" || $c === "\n")) {
				break;
			}
			$this->pos++;
		}
		if ($this->pos === $start) {
			// Stray character: skip it instead of looping forever
			$this->pos++;
			return $this->input[$start];
		}
		return substr($this->input, $start, $this->pos - $start);
	}
}
