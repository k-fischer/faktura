<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox\Mime;

/** A file attached to a mail, decoded. */
final class Attachment {
	public function __construct(
		public readonly string $name,
		/** as declared in the mail, may be wrong (application/octet-stream) */
		public readonly string $mimeType,
		public readonly string $content,
	) {
	}

	/**
	 * What the file really is, from its first bytes: pdf, xml (only
	 * e-invoices: CII or UBL), image, or null for anything else.
	 */
	public function kind(): ?string {
		$c = $this->content;
		if (str_starts_with(ltrim(substr($c, 0, 1024)), '%PDF')) {
			return 'pdf';
		}
		if (str_starts_with($c, "\x89PNG") || str_starts_with($c, "\xFF\xD8\xFF")
			|| (str_starts_with($c, 'RIFF') && substr($c, 8, 4) === 'WEBP')
			|| str_starts_with($c, "II*\x00") || str_starts_with($c, "MM\x00*")) {
			return 'image';
		}
		$head = ltrim(substr($c, 0, 4096), "\xEF\xBB\xBF \t\r\n");
		if (str_starts_with($head, '<') && preg_match('/CrossIndustryInvoice|urn:oasis:names:specification:ubl:schema:xsd:(Invoice|CreditNote)-2/', $head) === 1) {
			return 'xml';
		}
		return null;
	}

	/** File extension for the detected kind, so Nextcloud gets the MIME type right. */
	public function extension(): string {
		return match ($this->kind()) {
			'pdf' => 'pdf',
			'xml' => 'xml',
			'image' => match (true) {
				str_starts_with($this->content, "\x89PNG") => 'png',
				str_starts_with($this->content, 'RIFF') => 'webp',
				str_starts_with($this->content, 'II') || str_starts_with($this->content, 'MM') => 'tiff',
				default => 'jpg',
			},
			default => 'bin',
		};
	}
}
