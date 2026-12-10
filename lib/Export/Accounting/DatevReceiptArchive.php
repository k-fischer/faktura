<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Export\Accounting;

use DateTimeImmutable;
use DOMDocument;
use OCA\Faktura\Exception\ValidationException;
use ZipArchive;

/**
 * Receipt images for DATEV ("DATEV XML-Schnittstelle online", document.xml
 * version 5.0): a ZIP with the receipt files and a document.xml listing them
 * with a GUID each. The booking file links its bookings to these GUIDs in
 * the column "Beleglink" (BEDI "<GUID>"). The tax advisor uploads the ZIP
 * unchanged through DATEV Belegtransfer; DATEV keeps the GUIDs, so the links
 * work after the booking file is imported.
 */
final class DatevReceiptArchive {
	public const NAMESPACE = 'http://xml.datev.de/bedi/tps/document/v05.0';
	/** DATEV accepts at most 4999 documents per archive */
	public const MAX_DOCUMENTS = 4999;
	/** Belegkreis: 1 = incoming invoices (expenses), 2 = outgoing invoices */
	public const TYPE_INCOMING = 1;
	public const TYPE_OUTGOING = 2;

	/** @var list<array{guid: string, name: string, path: string, type: int}> */
	private array $documents = [];
	/** @var array<string, true> */
	private array $names = [];

	/**
	 * Stable GUID of a receipt: the same file of the same document always
	 * gets the same GUID, so a repeated export does not create duplicates.
	 */
	public static function guid(int $companyId, string $receipt, string $contentHash): string {
		$h = substr(hash('sha256', 'faktura|' . $companyId . '|' . $receipt . '|' . $contentHash), 0, 32);
		// RFC 4122 layout, version 5 / variant bits, uppercase like DATEV's examples
		$h[12] = '5';
		$h[16] = dechex((hexdec($h[16]) & 0x3) | 0x8);
		return strtoupper(sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20, 12)));
	}

	/**
	 * @param string $path local file with the content
	 * @param string $name readable file name, e.g. the document number
	 */
	public function add(string $guid, string $name, string $path, int $type): void {
		if (count($this->documents) >= self::MAX_DOCUMENTS) {
			throw new ValidationException(['period' => 'Too many receipts for one DATEV archive, export a shorter period']);
		}
		$name = str_replace(['/', '\\'], '_', $name);
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		$base = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($name, PATHINFO_FILENAME)), '_') ?: 'Beleg';
		$file = mb_substr($base, 0, 200) . ($ext !== '' ? '.' . $ext : '');
		if (isset($this->names[strtolower($file)])) {
			$file = mb_substr($base, 0, 160) . '_' . $guid . ($ext !== '' ? '.' . $ext : '');
		}
		$this->names[strtolower($file)] = true;
		$this->documents[] = ['guid' => $guid, 'name' => $file, 'path' => $path, 'type' => $type];
	}

	public function count(): int {
		return count($this->documents);
	}

	public function documentXml(DateTimeImmutable $now, string $description): string {
		$dom = new DOMDocument('1.0', 'UTF-8');
		$dom->formatOutput = true;
		$archive = $dom->createElementNS(self::NAMESPACE, 'archive');
		$archive->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
		$archive->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:schemaLocation', self::NAMESPACE . ' Document_v050.xsd');
		$archive->setAttribute('version', '5.0');
		$archive->setAttribute('generatingSystem', 'Faktura');
		$dom->appendChild($archive);
		$header = $dom->createElementNS(self::NAMESPACE, 'header');
		$archive->appendChild($header);
		$header->appendChild($dom->createElementNS(self::NAMESPACE, 'date', $now->format('Y-m-d\TH:i:s')));
		$header->appendChild($dom->createElementNS(self::NAMESPACE, 'description', mb_substr($description, 0, 255)));
		$content = $dom->createElementNS(self::NAMESPACE, 'content');
		$archive->appendChild($content);
		foreach ($this->documents as $d) {
			$document = $dom->createElementNS(self::NAMESPACE, 'document');
			$document->setAttribute('guid', $d['guid']);
			$document->setAttribute('type', (string)$d['type']);
			$document->setAttribute('processID', '1');
			$extension = $dom->createElementNS(self::NAMESPACE, 'extension');
			$extension->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'File');
			$extension->setAttribute('name', $d['name']);
			$document->appendChild($extension);
			$content->appendChild($document);
		}
		return (string)$dom->saveXML();
	}

	/** Writes the archive (document.xml and the files) to $target. */
	public function write(string $target, DateTimeImmutable $now, string $description): void {
		$zip = new ZipArchive();
		if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			throw new \RuntimeException('Cannot create the receipt archive');
		}
		$zip->addFromString('document.xml', $this->documentXml($now, $description));
		foreach ($this->documents as $d) {
			$zip->addFile($d['path'], $d['name']);
		}
		if (!$zip->close()) {
			throw new \RuntimeException('Cannot write the receipt archive');
		}
	}
}
