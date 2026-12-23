<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Imap;

/**
 * Small IMAP4rev1 client for what the receipt inbox needs: log in, list and
 * select folders, search, fetch headers and whole messages, set flags and
 * move messages. Written against RFC 3501 so the app needs neither the
 * PHP imap extension (gone from PHP 8.4) nor a large mail library.
 *
 * All message numbers are UIDs.
 */
final class ImapClient {
	private int $tag = 0;
	/** @var list<string> */
	private array $capabilities = [];

	public function __construct(
		private ImapStream $stream,
	) {
	}

	/**
	 * Opens a connection and logs in.
	 *
	 * @param 'ssl'|'starttls'|'none' $security
	 * @param list<string> $addresses see SocketStream::addresses()
	 */
	public static function connect(string $host, int $port, string $security, bool $verifyCertificate, string $user, #[\SensitiveParameter] string $password, int $timeout = 20, array $addresses = []): self {
		$client = new self(SocketStream::open($host, $port, $security, $verifyCertificate, $timeout, $addresses));
		try {
			$client->greeting();
			if ($security === 'starttls') {
				$client->startTls();
			}
			$client->login($user, $password);
		} catch (ImapException $e) {
			$client->stream->close();
			throw $e;
		}
		return $client;
	}

	public function greeting(): void {
		$line = $this->readLogicalLine();
		if (preg_match('/^\* (OK|PREAUTH)\b/i', $line) !== 1) {
			throw new ImapException('Not an IMAP server: ' . self::shorten($line), ImapException::CONNECT);
		}
		$this->readCapabilities($line);
	}

	public function startTls(): void {
		if ($this->capabilities === []) {
			$this->capability();
		}
		if (!in_array('STARTTLS', $this->capabilities, true)) {
			throw new ImapException('The server does not offer STARTTLS', ImapException::TLS);
		}
		$this->command('STARTTLS');
		$this->stream->startTls();
		// Capabilities from before TLS must not be trusted (RFC 3501 6.2.1)
		$this->capabilities = [];
	}

	public function login(string $user, #[\SensitiveParameter] string $password): void {
		try {
			$response = $this->command('LOGIN', [new Literal($user), new Literal($password)]);
		} catch (ImapException $e) {
			throw new ImapException('Login failed: ' . $e->getMessage(), ImapException::LOGIN, $e);
		}
		$this->readCapabilities($response['text']);
		if ($this->capabilities === []) {
			$this->capability();
		}
	}

	/** @return list<string> */
	public function capability(): array {
		$response = $this->command('CAPABILITY');
		foreach ($response['untagged'] as $line) {
			$this->readCapabilities($line);
		}
		return $this->capabilities;
	}

	public function hasCapability(string $name): bool {
		return in_array(strtoupper($name), $this->capabilities, true);
	}

	/**
	 * Folder names (UTF-8) that can be selected.
	 *
	 * @return list<string>
	 */
	public function listMailboxes(): array {
		$names = [];
		foreach ($this->command('LIST', ['""', '"*"'])['untagged'] as $line) {
			$tokens = ResponseParser::parse($line);
			if (strtoupper((string)($tokens[1] ?? '')) !== 'LIST' || !is_array($tokens[2] ?? null)) {
				continue;
			}
			$flags = array_map(fn ($f) => strtolower((string)$f), $tokens[2]);
			if (in_array('\\noselect', $flags, true) || in_array('\\nonexistent', $flags, true)) {
				continue;
			}
			$names[] = self::decodeMailbox((string)($tokens[4] ?? ''));
		}
		sort($names);
		return array_values(array_unique($names));
	}

	/** @return array{uidValidity: int, exists: int, uidNext: int} */
	public function select(string $mailbox, bool $readOnly = false): array {
		try {
			$response = $this->command($readOnly ? 'EXAMINE' : 'SELECT', [self::quote(self::encodeMailbox($mailbox))]);
		} catch (ImapException $e) {
			throw new ImapException(sprintf('Cannot open folder "%s": %s', $mailbox, $e->getMessage()), ImapException::MAILBOX, $e);
		}
		$info = ['uidValidity' => 0, 'exists' => 0, 'uidNext' => 0];
		foreach ($response['untagged'] as $line) {
			if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $line, $m) === 1) {
				$info['uidValidity'] = (int)$m[1];
			} elseif (preg_match('/\[UIDNEXT (\d+)\]/i', $line, $m) === 1) {
				$info['uidNext'] = (int)$m[1];
			} elseif (preg_match('/^\* (\d+) EXISTS/i', $line, $m) === 1) {
				$info['exists'] = (int)$m[1];
			}
		}
		return $info;
	}

	/**
	 * @param array{minUid?: int, since?: \DateTimeInterface, unseen?: bool} $criteria
	 * @return list<int> UIDs, ascending
	 */
	public function search(array $criteria): array {
		$args = [];
		if (($criteria['minUid'] ?? 0) > 0) {
			$args[] = 'UID ' . (int)$criteria['minUid'] . ':*';
		}
		if (isset($criteria['since'])) {
			$args[] = 'SINCE ' . $criteria['since']->format('j-M-Y');
		}
		if ($criteria['unseen'] ?? false) {
			$args[] = 'UNSEEN';
		}
		$response = $this->command('UID SEARCH', $args === [] ? ['ALL'] : $args);
		$uids = [];
		foreach ($response['untagged'] as $line) {
			if (preg_match('/^\* SEARCH\b(.*)$/i', rtrim($line), $m) === 1) {
				foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $n) {
					if (ctype_digit($n)) {
						$uids[] = (int)$n;
					}
				}
			}
		}
		// "n:*" always returns the newest message, even below n
		if (($criteria['minUid'] ?? 0) > 0) {
			$uids = array_filter($uids, fn (int $uid) => $uid >= $criteria['minUid']);
		}
		$uids = array_values(array_unique($uids));
		sort($uids);
		return $uids;
	}

	/**
	 * Size, flags and the main headers of messages.
	 *
	 * @param list<int> $uids
	 * @return array<int, array{size: int, flags: list<string>, headers: string}> by UID
	 */
	public function fetchHeaders(array $uids): array {
		if ($uids === []) {
			return [];
		}
		$out = [];
		foreach (array_chunk($uids, 100) as $chunk) {
			$response = $this->command('UID FETCH', [self::uidSet($chunk), '(UID RFC822.SIZE FLAGS BODY.PEEK[HEADER.FIELDS (FROM TO CC DELIVERED-TO SUBJECT MESSAGE-ID DATE)])']);
			foreach ($this->fetchItems($response['untagged']) as $item) {
				if (!isset($item['UID'])) {
					continue;
				}
				$headers = '';
				foreach ($item as $key => $value) {
					if (str_starts_with($key, 'BODY[')) {
						$headers = (string)$value;
					}
				}
				$out[(int)$item['UID']] = [
					'size' => (int)($item['RFC822.SIZE'] ?? 0),
					'flags' => array_map('strval', is_array($item['FLAGS'] ?? null) ? $item['FLAGS'] : []),
					'headers' => $headers,
				];
			}
		}
		return $out;
	}

	/** The whole message (RFC 5322), without setting \Seen. */
	public function fetchMessage(int $uid): string {
		$response = $this->command('UID FETCH', [(string)$uid, '(UID BODY.PEEK[])']);
		foreach ($this->fetchItems($response['untagged']) as $item) {
			if ((int)($item['UID'] ?? 0) === $uid && isset($item['BODY[]'])) {
				return (string)$item['BODY[]'];
			}
		}
		throw new ImapException(sprintf('Message %d not found', $uid), ImapException::PROTOCOL);
	}

	/** @param list<int> $uids @param list<string> $flags e.g. \Seen, \Flagged */
	public function addFlags(array $uids, array $flags): void {
		if ($uids !== []) {
			$this->command('UID STORE', [self::uidSet($uids), '+FLAGS.SILENT', '(' . implode(' ', $flags) . ')']);
		}
	}

	/**
	 * Moves messages to another folder: MOVE (RFC 6851) where the server
	 * has it, otherwise COPY + \Deleted + UID EXPUNGE (RFC 4315). Without
	 * either extension the originals stay, marked \Deleted, so other
	 * messages marked for deletion are never expunged by accident.
	 *
	 * @param list<int> $uids
	 */
	public function move(array $uids, string $mailbox): void {
		if ($uids === []) {
			return;
		}
		$target = self::quote(self::encodeMailbox($mailbox));
		$command = $this->hasCapability('MOVE') ? 'UID MOVE' : 'UID COPY';
		try {
			try {
				$this->command($command, [self::uidSet($uids), $target]);
			} catch (ImapException $e) {
				// The folder does not exist yet: create it and try again
				if (stripos($e->getMessage(), 'TRYCREATE') === false) {
					throw $e;
				}
				$this->command('CREATE', [$target]);
				$this->command($command, [self::uidSet($uids), $target]);
			}
		} catch (ImapException $e) {
			throw new ImapException(sprintf('Cannot move to folder "%s": %s', $mailbox, $e->getMessage()), ImapException::MAILBOX, $e);
		}
		if ($command === 'UID MOVE') {
			return;
		}
		$this->addFlags($uids, ['\\Deleted']);
		if ($this->hasCapability('UIDPLUS')) {
			$this->command('UID EXPUNGE', [self::uidSet($uids)]);
		}
	}

	/**
	 * Stores a message in a folder, e.g. a copy of a sent e-mail in "Sent"
	 * (RFC 3501 6.3.11).
	 *
	 * @param list<string> $flags
	 */
	public function append(string $mailbox, string $message, array $flags = ['\\Seen']): void {
		$target = self::quote(self::encodeMailbox($mailbox));
		$args = [$target, '(' . implode(' ', $flags) . ')', new Literal($message)];
		try {
			try {
				$this->command('APPEND', $args);
			} catch (ImapException $e) {
				// The folder does not exist yet: create it and try again
				if (stripos($e->getMessage(), 'TRYCREATE') === false) {
					throw $e;
				}
				$this->command('CREATE', [$target]);
				$this->command('APPEND', $args);
			}
		} catch (ImapException $e) {
			throw new ImapException(sprintf('Cannot store in folder "%s": %s', $mailbox, $e->getMessage()), ImapException::MAILBOX, $e);
		}
	}

	public function logout(): void {
		try {
			$this->command('LOGOUT');
		} catch (ImapException) {
			// The server may close before answering
		} finally {
			$this->stream->close();
		}
	}

	/**
	 * Sends a command and reads up to its tagged answer.
	 *
	 * @param list<string|Literal> $args
	 * @return array{untagged: list<string>, text: string}
	 */
	public function command(string $name, #[\SensitiveParameter] array $args = []): array {
		$tag = 'F' . (++$this->tag);
		$line = $tag . ' ' . $name;
		foreach ($args as $arg) {
			if ($arg instanceof Literal) {
				if ($arg->canQuote()) {
					$line .= ' ' . self::quote($arg->value);
					continue;
				}
				$this->stream->write($line . ' {' . strlen($arg->value) . "}\r\n");
				$this->awaitContinuation($tag);
				$line = $arg->value;
				continue;
			}
			$line .= ' ' . $arg;
		}
		$this->stream->write($line . "\r\n");
		$untagged = [];
		while (true) {
			$response = $this->readLogicalLine();
			if (str_starts_with($response, $tag . ' ')) {
				$status = strtoupper((string)strtok(substr($response, strlen($tag) + 1), ' '));
				if ($status !== 'OK') {
					throw new ImapException(self::shorten(substr($response, strlen($tag) + 1)), ImapException::PROTOCOL);
				}
				return ['untagged' => $untagged, 'text' => $response];
			}
			if (str_starts_with($response, '* BYE')) {
				if ($name === 'LOGOUT') {
					continue;
				}
				throw new ImapException('Server closed the connection: ' . self::shorten($response), ImapException::CONNECT);
			}
			if (str_starts_with($response, '* ')) {
				$untagged[] = $response;
			}
		}
	}

	private function awaitContinuation(string $tag): void {
		while (true) {
			$line = $this->readLogicalLine();
			if (str_starts_with($line, '+')) {
				return;
			}
			if (str_starts_with($line, $tag . ' ')) {
				throw new ImapException(self::shorten(substr($line, strlen($tag) + 1)), ImapException::PROTOCOL);
			}
		}
	}

	/** A response line with all its literals. */
	private function readLogicalLine(): string {
		$out = '';
		while (true) {
			$line = $this->stream->readLine();
			$out .= $line;
			if (preg_match('/\{(\d+)\+?\}\r?\n$/', $line, $m) === 1) {
				$out .= $this->stream->read((int)$m[1]);
				continue;
			}
			return $out;
		}
	}

	/**
	 * @param list<string> $untagged
	 * @return list<array<string, mixed>>
	 */
	private function fetchItems(array $untagged): array {
		$items = [];
		foreach ($untagged as $line) {
			$tokens = ResponseParser::parse($line);
			if (strtoupper((string)($tokens[2] ?? '')) !== 'FETCH' || !is_array($tokens[3] ?? null)) {
				continue;
			}
			$item = [];
			$list = $tokens[3];
			for ($i = 0; $i + 1 < count($list); $i += 2) {
				$key = strtoupper((string)$list[$i]);
				// BODY[] answers BODY.PEEK[]; strip a partial "<0>" origin
				$key = (string)preg_replace('/<\d+>$/', '', $key);
				$item[$key] = $list[$i + 1];
			}
			$items[] = $item;
		}
		return $items;
	}

	private function readCapabilities(string $line): void {
		if (preg_match('/\[?CAPABILITY ([^\]\r\n]*)/i', $line, $m) === 1) {
			$this->capabilities = array_values(array_filter(array_map('strtoupper', explode(' ', trim($m[1])))));
		}
	}

	/** @param list<int> $uids */
	private static function uidSet(array $uids): string {
		return implode(',', array_map('intval', $uids));
	}

	public static function quote(string $value): string {
		return '"' . addcslashes($value, '"\\') . '"';
	}

	/** Folder names travel as "modified UTF-7" (RFC 3501 5.1.3). */
	public static function encodeMailbox(string $name): string {
		return preg_match('/[^\x20-\x7E]/', $name) === 1 || str_contains($name, '&')
			? (string)mb_convert_encoding($name, 'UTF7-IMAP', 'UTF-8')
			: $name;
	}

	public static function decodeMailbox(string $name): string {
		return str_contains($name, '&') ? (string)mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP') : $name;
	}

	private static function shorten(string $text): string {
		return mb_substr(trim($text), 0, 200);
	}
}
