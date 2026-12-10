<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Sepa;

/**
 * Supported pain.008 message versions.
 *
 * pain.008.001.08 (ISO 20022 version 2019) is the version required by the
 * EPC implementation guidelines since November 2023 and preferred by AT/DE
 * banks. pain.008.001.02 (version 2009) is still accepted by some AT/DE
 * banks; German banks announced that they accept it after November 2026 only
 * by individual agreement, so it is kept for compatibility only.
 */
enum Pain008Version: string {
	case V08 = 'pain.008.001.08';
	case V02 = 'pain.008.001.02';

	public function namespaceUri(): string {
		return 'urn:iso:std:iso:20022:tech:xsd:' . $this->value;
	}

	/** Element name of the BIC inside FinInstnId. */
	public function bicElement(): string {
		return $this === self::V08 ? 'BICFI' : 'BIC';
	}
}
