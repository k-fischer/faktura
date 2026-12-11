<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Inbox;

use OCA\Faktura\Inbox\Imap\ImapClient;
use OCA\Faktura\Inbox\Imap\ImapException;
use OCA\Faktura\Inbox\Imap\ResponseParser;
use PHPUnit\Framework\TestCase;

final class ImapClientTest extends TestCase {
	private static function transcript(string ...$lines): string {
		return implode("\r\n", $lines) . "\r\n";
	}

	public function testParserHandlesListsStringsLiteralsAndSections(): void {
		$tokens = ResponseParser::parse("* 12 FETCH (UID 34 FLAGS (\\Seen \\Flagged) BODY[HEADER.FIELDS (FROM SUBJECT)] {5}\r\nab\"c) INTERNALDATE \"1-Dec-2026 10:00:00 +0100\" X NIL)\r\n");
		self::assertSame(['*', '12', 'FETCH', ['UID', '34', 'FLAGS', ['\\Seen', '\\Flagged'], 'BODY[HEADER.FIELDS (FROM SUBJECT)]', 'ab"c)', 'INTERNALDATE', '1-Dec-2026 10:00:00 +0100', 'X', null]], $tokens);
		self::assertSame(['*', 'LIST', ['\\HasNoChildren'], '/', 'a "b" \\c'], ResponseParser::parse('* LIST (\\HasNoChildren) "/" "a \\"b\\" \\\\c"'));
	}

	public function testLoginSelectSearchFetch(): void {
		$header = "From: Shop <billing@shop.example>\r\nSubject: Ihre Rechnung\r\n\r\n";
		$message = "Subject: x\r\n\r\nbody";
		$stream = new FakeStream(self::transcript(
			'* OK [CAPABILITY IMAP4rev1 STARTTLS] ready',
			'+ ready for literal',
			'F1 OK [CAPABILITY IMAP4rev1 MOVE UIDPLUS] Logged in',
			'* FLAGS (\\Seen)',
			'* 3 EXISTS',
			'* OK [UIDVALIDITY 777] ok',
			'* OK [UIDNEXT 12] ok',
			'F2 OK [READ-WRITE] SELECT completed',
			'* SEARCH 9 10 11',
			'F3 OK done',
			'* 2 FETCH (UID 10 RFC822.SIZE 1234 FLAGS () BODY[HEADER.FIELDS (FROM TO CC DELIVERED-TO SUBJECT MESSAGE-ID DATE)] {' . strlen($header) . '}',
		) . $header . self::transcript(
			')',
			'* 3 FETCH (FLAGS (\\Seen) UID 11 RFC822.SIZE 99 BODY[HEADER.FIELDS (FROM TO CC DELIVERED-TO SUBJECT MESSAGE-ID DATE)] "")',
			'F4 OK done',
			'* 2 FETCH (UID 10 BODY[] {' . strlen($message) . '}',
		) . $message . self::transcript(
			')',
			'F5 OK done',
			'F6 OK stored',
			'F7 OK moved',
		));
		$client = new ImapClient($stream);
		$client->greeting();
		$client->login('me@example.org', 'pä"ss');
		self::assertTrue($client->hasCapability('MOVE'));
		self::assertSame(['uidValidity' => 777, 'exists' => 3, 'uidNext' => 12], $client->select('INBOX'));
		self::assertSame([10, 11], $client->search(['minUid' => 10, 'since' => new \DateTimeImmutable('2026-12-01'), 'unseen' => true]));
		$headers = $client->fetchHeaders([10, 11]);
		self::assertSame(1234, $headers[10]['size']);
		self::assertSame($header, $headers[10]['headers']);
		self::assertSame(['\\Seen'], $headers[11]['flags']);
		self::assertSame($message, $client->fetchMessage(10));
		$client->addFlags([10], ['\\Seen']);
		$client->move([10], 'Archiv/Belege übernommen');

		$sent = explode("\r\n", $stream->sent);
		// Password with 8-bit characters goes as a literal
		self::assertSame('F1 LOGIN "me@example.org" {6}', $sent[0]);
		self::assertSame('pä"ss', $sent[1]);
		self::assertSame('F2 SELECT "INBOX"', $sent[2]);
		self::assertSame('F3 UID SEARCH UID 10:* SINCE 1-Dec-2026 UNSEEN', $sent[3]);
		self::assertStringStartsWith('F4 UID FETCH 10,11 (UID RFC822.SIZE FLAGS BODY.PEEK[HEADER.FIELDS', $sent[4]);
		self::assertSame('F5 UID FETCH 10 (UID BODY.PEEK[])', $sent[5]);
		self::assertSame('F6 UID STORE 10 +FLAGS.SILENT (\\Seen)', $sent[6]);
		self::assertSame('F7 UID MOVE 10 "Archiv/Belege &APw-bernommen"', $sent[7]);
	}

	public function testLiteralWaitsForContinuation(): void {
		// The server sends "+" before the client may send the literal
		$stream = new FakeStream(self::transcript('* OK hi', '+ go ahead', 'F1 OK [CAPABILITY IMAP4rev1] ok'));
		$client = new ImapClient($stream);
		$client->greeting();
		$client->login('user', "line\nbreak");
		self::assertSame("F1 LOGIN \"user\" {10}\r\nline\nbreak\r\n", $stream->sent);
	}

	public function testMoveWithoutMoveExtensionCopiesAndExpungesOnlyThoseMessages(): void {
		$stream = new FakeStream(self::transcript('* OK [CAPABILITY IMAP4rev1 UIDPLUS] hi', 'F1 OK done', 'F2 OK done', 'F3 OK done', 'F4 OK done'));
		$client = new ImapClient($stream);
		$client->greeting();
		$client->login('u', 'p');
		$client->move([5, 6], 'Done');
		self::assertSame(['F1 LOGIN "u" "p"', 'F2 UID COPY 5,6 "Done"', 'F3 UID STORE 5,6 +FLAGS.SILENT (\\Deleted)', 'F4 UID EXPUNGE 5,6', ''], explode("\r\n", $stream->sent));
	}

	public function testMoveCreatesMissingFolder(): void {
		$stream = new FakeStream(self::transcript('* OK [CAPABILITY IMAP4rev1 MOVE] hi', 'F1 OK done', 'F2 NO [TRYCREATE] no such mailbox', 'F3 OK created', 'F4 OK moved'));
		$client = new ImapClient($stream);
		$client->greeting();
		$client->login('u', 'p');
		$client->move([7], 'Belege');
		self::assertSame(['F1 LOGIN "u" "p"', 'F2 UID MOVE 7 "Belege"', 'F3 CREATE "Belege"', 'F4 UID MOVE 7 "Belege"', ''], explode("\r\n", $stream->sent));
	}

	public function testFailedLoginIsReported(): void {
		$client = new ImapClient(new FakeStream(self::transcript('* OK hi', 'F1 NO [AUTHENTICATIONFAILED] Invalid credentials')));
		$client->greeting();
		try {
			$client->login('u', 'wrong');
			self::fail('expected an exception');
		} catch (ImapException $e) {
			self::assertSame('login', $e->kind());
			self::assertStringContainsString('Invalid credentials', $e->getMessage());
		}
	}

	public function testStartTlsAndMailboxList(): void {
		$stream = new FakeStream(self::transcript(
			'* OK [CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED] hi',
			'F1 OK begin TLS',
			'F2 OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] ok',
			'* LIST (\\HasNoChildren) "/" INBOX',
			'* LIST (\\Noselect \\HasChildren) "/" "Archiv"',
			'* LIST (\\HasNoChildren) "/" "Archiv/Eing&AOQ-nge"',
			'F3 OK done',
		));
		$client = new ImapClient($stream);
		$client->greeting();
		$client->startTls();
		self::assertTrue($stream->tls);
		$client->login('u', 'p');
		self::assertSame(['Archiv/Eingänge', 'INBOX'], $client->listMailboxes());
	}

	public function testNotAnImapServer(): void {
		$this->expectException(ImapException::class);
		(new ImapClient(new FakeStream(self::transcript('220 smtp.example.org ESMTP'))))->greeting();
	}
}
