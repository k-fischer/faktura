<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Export\Accounting;

use DateTimeImmutable;
use OCA\Faktura\Export\Accounting\DatevReceiptArchive;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class DatevReceiptArchiveTest extends TestCase {
	public function testGuidIsStableAndWellFormed(): void {
		$a = DatevReceiptArchive::guid(1, 'document:5', 'abc');
		$this->assertSame($a, DatevReceiptArchive::guid(1, 'document:5', 'abc'));
		$this->assertNotSame($a, DatevReceiptArchive::guid(1, 'document:5', 'abd'), 'changed file, new GUID');
		$this->assertNotSame($a, DatevReceiptArchive::guid(2, 'document:5', 'abc'));
		$this->assertMatchesRegularExpression('/^[0-9A-F]{8}-[0-9A-F]{4}-5[0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}$/', $a);
	}

	public function testArchiveListsEveryFile(): void {
		$dir = sys_get_temp_dir() . '/faktura-receipts-' . bin2hex(random_bytes(4));
		mkdir($dir);
		file_put_contents("$dir/a", '%PDF-1.7 a');
		file_put_contents("$dir/b", 'jpeg');
		$archive = new DatevReceiptArchive();
		$archive->add('11111111-1111-5111-8111-111111111111', 'RE-2026/0001.pdf', "$dir/a", DatevReceiptArchive::TYPE_OUTGOING);
		$archive->add('22222222-2222-5222-8222-222222222222', 'RE-2026/0001.pdf', "$dir/b", DatevReceiptArchive::TYPE_INCOMING);
		$archive->write("$dir/out.zip", new DateTimeImmutable('2026-12-10 09:30:00'), 'Faktura 2026-12');

		$zip = new ZipArchive();
		$this->assertTrue($zip->open("$dir/out.zip"));
		$xml = new \DOMDocument();
		$xml->loadXML((string)$zip->getFromName('document.xml'));
		$x = new \DOMXPath($xml);
		$x->registerNamespace('d', DatevReceiptArchive::NAMESPACE);
		$this->assertSame('5.0', $x->evaluate('string(/d:archive/@version)'));
		$this->assertSame('2026-12-10T09:30:00', $x->evaluate('string(/d:archive/d:header/d:date)'));
		$names = [];
		foreach ($x->query('//d:document') as $doc) {
			$names[] = $x->evaluate('string(d:extension/@name)', $doc);
		}
		$this->assertSame(['RE-2026_0001.pdf', 'RE-2026_0001_22222222-2222-5222-8222-222222222222.pdf'], $names, 'sanitised and unique');
		$this->assertSame('2', $x->evaluate('string(//d:document[1]/@type)'));
		$this->assertSame('File', $x->evaluate('string(//d:document[1]/d:extension/@*[local-name()="type"])'));
		$this->assertSame('%PDF-1.7 a', $zip->getFromName('RE-2026_0001.pdf'));
		$zip->close();

		$this->writeSample($xml->saveXML());
		array_map('unlink', glob("$dir/*"));
		rmdir($dir);
	}

	/** For a manual check against DATEV's Document_v050.xsd (not redistributable). */
	private function writeSample(string $xml): void {
		$dir = dirname(__DIR__, 4) . '/build/samples/datev';
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}
		@file_put_contents($dir . '/document.xml', $xml);
	}
}
