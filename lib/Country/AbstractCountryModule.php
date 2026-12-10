<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Country;

use DateTimeImmutable;
use OCA\Faktura\EInvoice\InvoiceData;

abstract class AbstractCountryModule implements CountryModule {
	/** @return list<VatRate> all rates ever known, including expired ones */
	abstract protected function getAllVatRates(): array;

	public const CATEGORY_REVERSE_CHARGE = 'AE';
	public const CATEGORY_INTRA_COMMUNITY = 'K';
	public const CATEGORY_EXPORT = 'G';

	public function getVatRates(DateTimeImmutable $date): array {
		$rates = array_values(array_filter(
			$this->getAllVatRates(),
			static fn (VatRate $rate): bool => $rate->isValidOn($date),
		));
		// Cross-border cases without domestic VAT, the same in every EU country
		$rates[] = new VatRate('reverse_charge', self::CATEGORY_REVERSE_CHARGE, '0', '0 % Reverse Charge (Steuerschuld beim Kunden)');
		$rates[] = new VatRate('intra_community', self::CATEGORY_INTRA_COMMUNITY, '0', '0 % innergemeinschaftliche Lieferung');
		$rates[] = new VatRate('export', self::CATEGORY_EXPORT, '0', '0 % Ausfuhr (Drittland)');
		return $rates;
	}

	public function getExemptionNote(string $category, string $language = 'de'): ?string {
		if ($category === 'E') {
			return $this->getSmallBusinessNote($language);
		}
		$notes = $this->exemptionNotes()[$language === 'en' ? 'en' : 'de'];
		return $notes[$category] ?? null;
	}

	/**
	 * Notes for reverse charge, intra-Community supplies and exports.
	 *
	 * @return array{de: array<string, string>, en: array<string, string>}
	 */
	abstract protected function exemptionNotes(): array;

	public function checkInvoice(InvoiceData $invoice): array {
		return [];
	}

	protected static function date(string $ymd): DateTimeImmutable {
		return new DateTimeImmutable($ymd);
	}
}
