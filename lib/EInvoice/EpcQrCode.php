<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Vendor\chillerlan\QRCode\Output\QROutputInterface;
use OCA\Faktura\Vendor\chillerlan\QRCode\QRCode;
use OCA\Faktura\Vendor\chillerlan\QRCode\QROptions;

/**
 * EPC QR code ("GiroCode", "Zahlen mit Code"): a SEPA credit transfer that
 * banking apps in AT and DE can scan. Format: EPC069-12, version 002, UTF-8.
 */
final class EpcQrCode {
	/**
	 * @return ?string payload, null when the transfer cannot be encoded
	 *                 (not EUR, no or invalid IBAN, amount out of range)
	 */
	public static function payload(string $name, string $iban, ?string $bic, Money $amount, string $reference): ?string {
		$iban = strtoupper(str_replace(' ', '', $iban));
		$bic = strtoupper(str_replace(' ', '', (string)$bic));
		$value = $amount->toDecimalString();
		if ($amount->getCurrency() !== 'EUR' || preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1
			|| $amount->isZero() || $amount->isNegative() || (float)$value > 999999999.99) {
			return null;
		}
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
		if ($name === '') {
			return null;
		}
		return implode("\n", [
			'BCD', '002', '1', 'SCT',
			preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', $bic) === 1 ? $bic : '',
			mb_substr($name, 0, 70),
			$iban,
			'EUR' . $value,
			'', '',
			mb_substr(trim($reference), 0, 140),
		]);
	}

	/** PNG as data URI; null when GD is missing. */
	public static function png(string $payload): ?string {
		if (!extension_loaded('gd')) {
			return null;
		}
		$options = new QROptions([
			'outputType' => QROutputInterface::GDIMAGE_PNG,
			// EPC069-12 requires error correction level M
			'eccLevel' => QRCode::ECC_M,
			'scale' => 8,
			'quietzoneSize' => 2,
			'outputBase64' => true,
		]);
		return (new QRCode($options))->render($payload);
	}
}
