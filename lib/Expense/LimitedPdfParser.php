<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense;

use OCA\Faktura\Vendor\Smalot\PdfParser\Config;
use OCA\Faktura\Vendor\Smalot\PdfParser\Element\ElementArray;
use OCA\Faktura\Vendor\Smalot\PdfParser\Element\ElementXRef;
use OCA\Faktura\Vendor\Smalot\PdfParser\Page;
use OCA\Faktura\Vendor\Smalot\PdfParser\Parser;
use OCA\Faktura\Vendor\Smalot\PdfParser\PDFObject;
use OCA\Faktura\Vendor\Smalot\PdfParser\RawData\FilterHelper;
use OCA\Faktura\Vendor\Smalot\PdfParser\RawData\RawDataParser;
use OCA\Faktura\Vendor\Smalot\PdfParser\XObject\Image;

/**
 * PDF parser for receipts from outside. A PDF of 1 MB can unpack to
 * gigabytes; running out of memory cannot be caught and would end the whole
 * background job. The limit of the library counts per stream only, so this
 * one counts the unpacked bytes of the whole file. Streams beyond it stay
 * packed, i.e. their content is not found.
 */
final class LimitedPdfParser extends Parser {
	public const MAX_UNPACKED = 32 * 1024 * 1024;
	/** Reading the text takes up to 140 times the size of a page's content, for all pages some 1 s per MB */
	private const MAX_PAGE_CONTENT = 2 * 1024 * 1024;
	private const MAX_TEXT_CONTENT = 8 * 1024 * 1024;

	/** Whether something was left out because of a limit */
	private bool $cut = false;

	public function __construct() {
		$config = new Config();
		// Only text and attachments are read; scans would use up the limit
		$config->setRetainImageContent(false);
		parent::__construct([], $config);
		$this->rawDataParser = new class([], $config, $this->cut) extends RawDataParser {
			public function __construct(array $cfg, Config $config, bool &$cut) {
				parent::__construct($cfg, $config);
				$this->filterHelper = new class($cut) extends FilterHelper {
					private int $left = LimitedPdfParser::MAX_UNPACKED;

					public function __construct(
						private bool &$cut,
					) {
					}

					public function decodeFilter(string $filter, string $data, int $decodeMemoryLimit = 0): string {
						if ($this->left > 0) {
							$decoded = parent::decodeFilter($filter, $data, $this->left);
							// Reaching the limit may mean the content was cut off
							$this->left -= strlen($decoded);
						}
						if ($this->left <= 0) {
							$this->cut = true;
							// The parser catches this and keeps the packed stream
							throw new \RuntimeException('PDF unpacks to too much data');
						}
						return $decoded;
					}
				};
			}

			/** The library only knows images with the optional "/Type /XObject"; scans often come without. */
			protected function decodeStream(string $pdfData, array $xref, array $sdic, string $stream): array {
				foreach ($sdic as $i => $entry) {
					if ($entry[0] === '/' && $entry[1] === 'Subtype' && ($sdic[$i + 1][1] ?? null) === 'Image') {
						return ['', []];
					}
				}
				return parent::decodeStream($pdfData, $xref, $sdic, $stream);
			}
		};
	}

	/**
	 * Text of the pages. Pages with extremely much content (drawings) are
	 * left out, as is the end of extremely long files.
	 *
	 * @param ?bool $cut set to true when something was left out
	 * @throws \Exception when the file cannot be read
	 */
	public static function text(string $content, ?bool &$cut = null): string {
		$texts = [];
		$total = 0;
		$parser = new self();
		try {
			foreach ($parser->parseContent($content)->getPages() as $page) {
				$size = self::contentSize($page);
				if ($size > self::MAX_PAGE_CONTENT) {
					$parser->cut = true;
					continue;
				}
				$total += $size;
				if ($total > self::MAX_TEXT_CONTENT) {
					$parser->cut = true;
					break;
				}
				$texts[] = trim($page->getText());
			}
		} finally {
			$cut = $parser->cut;
		}
		return implode("\n\n", array_filter($texts, static fn (string $t): bool => $t !== ''));
	}

	/** Bytes that Page::getText() goes through; a part can be listed more than once. */
	private static function contentSize(Page $page): int {
		$contents = $page->get('Contents');
		$parts = match (true) {
			$contents instanceof ElementArray => $contents->getContent(),
			// The list of parts can be an object of its own
			$contents instanceof PDFObject && is_numeric(key($contents->getHeader()->getElements())) => $contents->getHeader()->getElements(),
			default => [$contents],
		};
		$size = 0;
		foreach ([...array_values($parts), ...array_values($page->getXObjects())] as $part) {
			$part = $part instanceof ElementXRef ? $part->getObject() : $part;
			$size += $part instanceof PDFObject && !$part instanceof Image ? strlen((string)$part->getContent()) : 0;
		}
		return $size;
	}
}
