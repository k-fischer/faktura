<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use OCA\Faktura\Vendor\Dompdf\FontMetrics;

/**
 * dompdf keeps the font files it found by name for the whole PHP process. In
 * a job that creates several PDFs the next one would get the font of the
 * template before it, whose folder is already deleted. Looks them up each time.
 */
final class PdfFonts extends FontMetrics {
	public function getFont($familyRaw, $subtypeRaw = 'normal') {
		$family = $this->getFontFamilies()[strtolower(str_replace(["'", '"'], '', (string)($familyRaw ?: $this->getOptions()->getDefaultFont())))] ?? [];
		$subtype = strtolower($subtypeRaw ?: 'normal');
		// Without a family dompdf asks for any font it can fall back to
		return $family[$subtype] ?? ($familyRaw ? null : ($family['normal'] ?? null));
	}
}
