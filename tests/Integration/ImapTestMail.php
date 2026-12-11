<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration;

/** Delivers test mails to the GreenMail server of the CI run over plain SMTP. */
final class ImapTestMail {
	public const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

	/** @param array<string, string> $attachments name => content */
	public static function send(string $host, int $port, string $from, string $to, string $subject, array $attachments): void {
		$boundary = 'b' . bin2hex(random_bytes(6));
		$body = "From: $from\r\nTo: $to\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@test>\r\n"
			. 'Date: ' . date(DATE_RFC2822) . "\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=$boundary\r\n\r\n"
			. "--$boundary\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nAnbei die Rechnung.\r\n";
		foreach ($attachments as $name => $content) {
			$body .= "--$boundary\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=\"$name\"\r\n"
				. "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($content)) ;
		}
		$body .= "--$boundary--\r\n";
		$socket = stream_socket_client("tcp://$host:$port", $errno, $error, 10);
		if ($socket === false) {
			throw new \RuntimeException("SMTP: $error");
		}
		$expect = static function (string $code) use ($socket): void {
			do {
				$line = (string)fgets($socket);
			} while (isset($line[3]) && $line[3] === '-');
			if (!str_starts_with($line, $code)) {
				throw new \RuntimeException('SMTP: ' . $line);
			}
		};
		$expect('220');
		foreach (['HELO test', 'MAIL FROM:<' . self::address($from) . '>', "RCPT TO:<$to>", 'DATA'] as $i => $command) {
			fwrite($socket, $command . "\r\n");
			$expect($i === 3 ? '354' : '250');
		}
		fwrite($socket, str_replace("\r\n.", "\r\n..", $body) . "\r\n.\r\n");
		$expect('250');
		fwrite($socket, "QUIT\r\n");
		fclose($socket);
	}

	private static function address(string $from): string {
		return preg_match('/<([^>]+)>/', $from, $m) === 1 ? $m[1] : $from;
	}
}
