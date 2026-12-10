<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

/** The generated files of one document, as raw bytes. */
final class RenderedInvoice {
	public function __construct(
		/** PDF/A-3 with embedded factur-x.xml */
		public readonly string $pdf,
		/** CII XML, profile EN 16931 (same as embedded) */
		public readonly string $xml,
		/** XRechnung 3 CII XML, only for public sector buyers */
		public readonly ?string $xrechnungXml = null,
	) {
	}
}
