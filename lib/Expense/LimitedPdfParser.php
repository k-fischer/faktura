<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense;

use OCA\Faktura\Vendor\Smalot\PdfParser\Config;
use OCA\Faktura\Vendor\Smalot\PdfParser\Document;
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
 * packed, i.e. their content is not found. Every value in the file becomes
 * an object many times its size: a file with too many of them is not read.
 */
final class LimitedPdfParser extends Parser {
	public const MAX_UNPACKED = 32 * 1024 * 1024;
	/** Names, numbers, lists … outside of page contents; a page needs some hundred */
	public const MAX_VALUES = 500000;
	/** Unpacked size of the lists of objects, with a few bytes for each */
	public const MAX_XREF = 256 * 1024;
	/** Lists of objects; each version of a file that was changed adds one */
	public const MAX_XREF_PARTS = 500;
	/** Reading the text takes up to 140 times the size of a page's content, for all pages some 1 s per MB */
	private const MAX_PAGE_CONTENT = 2 * 1024 * 1024;
	private const MAX_TEXT_CONTENT = 8 * 1024 * 1024;

	/** Whether something was left out because of a limit */
	private bool $cut = false;
	private int $values = 0;

	public function __construct() {
		$config = new Config();
		// Only text and attachments are read; scans would use up the limit
		$config->setRetainImageContent(false);
		parent::__construct([], $config);
		$this->rawDataParser = new class([], $config, $this->cut, $this->count(...)) extends RawDataParser {
			public function __construct(
				array $cfg,
				Config $config,
				bool &$cut,
				private \Closure $count,
			) {
				parent::__construct($cfg, $config);
				$this->filterHelper = new class($cut) extends FilterHelper {
					private int $left = LimitedPdfParser::MAX_UNPACKED;
					private int $xrefLeft = LimitedPdfParser::MAX_XREF;
					public bool $xref = false;

					public function __construct(
						private bool &$cut,
					) {
					}

					public function decodeFilter(string $filter, string $data, int $decodeMemoryLimit = 0): string {
						if ($this->xref) {
							$decoded = $this->xrefLeft > 0 ? parent::decodeFilter($filter, $data, $this->xrefLeft) : '';
							$this->xrefLeft -= strlen($decoded);
							if ($this->xrefLeft <= 0) {
								$this->cut = true;
								throw new \RuntimeException('PDF has too many objects');
							}
							return $decoded;
						}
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

			protected function getRawObject(string $pdfData, int $offset = 0, ?array $headerDic = null, int $depth = 0): array {
				($this->count)(1);
				return parent::getRawObject($pdfData, $offset, $headerDic, $depth);
			}

			protected function getXrefData(string $pdfData, int $offset = 0, array $xref = [], array $visitedOffsets = []): array {
				if (count($visitedOffsets) > LimitedPdfParser::MAX_XREF_PARTS) {
					($this->count)(LimitedPdfParser::MAX_VALUES + 1);
				}
				return parent::getXrefData($pdfData, $offset, $xref, $visitedOffsets);
			}

			/** Every line of the table becomes an object, also when it points nowhere. */
			protected function decodeXref(string $pdfData, int $startxref, array $xref = [], array $visitedOffsets = []): array {
				$table = substr($pdfData, $startxref + 4, strspn($pdfData, "0123456789 nf\r\n\t\0\f", $startxref + 4));
				($this->count)(substr_count($table, 'n'));
				return parent::decodeXref($pdfData, $startxref, $xref, $visitedOffsets);
			}

			protected function decodeXrefStream(string $pdfData, int $startxref, array $xref = [], array $visitedOffsets = []): array {
				$this->filterHelper->xref = true;
				try {
					return parent::decodeXrefStream($pdfData, $startxref, $xref, $visitedOffsets);
				} finally {
					$this->filterHelper->xref = false;
				}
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

	/** The objects of an object stream are not read by RawDataParser. */
	protected function parseObject(string $id, array $structure, ?Document $document) {
		$isObjectStream = false;
		$hasStream = in_array('stream', array_map(static fn ($part) => is_array($part) ? $part[0] : null, $structure), true);
		foreach ($structure as $part) {
			if (!is_array($part)) {
				continue;
			}
			if ($hasStream && $part[0] === '<<' && is_array($part[1])) {
				// Asked like the library does: the name can be written in several ways
				$isObjectStream = $isObjectStream || $this->parseHeader($part[1], $document)->get('Type')->equals('ObjStm');
			} elseif ($part[0] === 'stream' && $isObjectStream) {
				$this->count((int)preg_match_all('~[\[\]<>/(]|[^\s\0\[\]<>/(]+~', (string)($part[3][0] ?? $part[1])));
			}
		}
		parent::parseObject($id, $structure, $document);
	}

	private function count(int $values): void {
		$this->values += $values;
		if ($this->values > self::MAX_VALUES) {
			$this->cut = true;
			throw new \RuntimeException('PDF has too many objects');
		}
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
