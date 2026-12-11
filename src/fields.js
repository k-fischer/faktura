// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

/** Countries offered in forms; the server accepts any ISO code. */
export function countryOptions() {
	return [
		{ value: 'AT', label: t('faktura', 'Austria') },
		{ value: 'DE', label: t('faktura', 'Germany') },
		{ value: 'CH', label: t('faktura', 'Switzerland') },
		{ value: 'LI', label: t('faktura', 'Liechtenstein') },
		{ value: 'IT', label: t('faktura', 'Italy') },
		{ value: 'FR', label: t('faktura', 'France') },
		{ value: 'NL', label: t('faktura', 'Netherlands') },
		{ value: 'BE', label: t('faktura', 'Belgium') },
		{ value: 'LU', label: t('faktura', 'Luxembourg') },
		{ value: 'CZ', label: t('faktura', 'Czechia') },
		{ value: 'SK', label: t('faktura', 'Slovakia') },
		{ value: 'HU', label: t('faktura', 'Hungary') },
		{ value: 'SI', label: t('faktura', 'Slovenia') },
		{ value: 'PL', label: t('faktura', 'Poland') },
		{ value: 'GB', label: t('faktura', 'United Kingdom') },
		{ value: 'US', label: t('faktura', 'United States') },
	]
}

/** Countries with a country module (VAT rates, legal texts). */
export function companyCountryOptions() {
	return countryOptions().filter((c) => ['AT', 'DE'].includes(c.value))
}

/**
 *
 */
export function companyFields() {
	return [
		{ key: 'name', label: t('faktura', 'Company name'), required: true, wide: true },
		{ key: 'legalForm', label: t('faktura', 'Legal form') },
		{ key: 'countryCode', label: t('faktura', 'Country'), type: 'select', options: companyCountryOptions(), required: true },
		// The address is mandatory on every invoice (and in the e-invoice), so ask for it right away
		{ key: 'street', label: t('faktura', 'Street'), wide: true, required: true },
		{ key: 'postalCode', label: t('faktura', 'Postal code'), required: true },
		{ key: 'city', label: t('faktura', 'City'), required: true },
		{ key: 'section-contact', type: 'section', label: t('faktura', 'Contact') },
		{ key: 'email', label: t('faktura', 'E-mail'), type: 'email' },
		{ key: 'phone', label: t('faktura', 'Phone'), type: 'tel' },
		{ key: 'website', label: t('faktura', 'Website'), type: 'url' },
		{ key: 'section-tax', type: 'section', label: t('faktura', 'Tax') },
		{ key: 'vatId', label: t('faktura', 'VAT ID') },
		{ key: 'taxNumber', label: t('faktura', 'Tax number') },
		{ key: 'peppolId', label: t('faktura', 'Peppol ID'), helper: t('faktura', 'Peppol participant ID as scheme:ID, e.g. 9915:ATU12345678. Empty: derived from the VAT ID where possible') },
		{ key: 'registerNumber', label: t('faktura', 'Company register number') },
		{ key: 'registerCourt', label: t('faktura', 'Register court') },
		{ key: 'smallBusiness', label: t('faktura', 'Small business (no VAT charged)'), type: 'switch' },
		{ key: 'vatCashBasis', label: t('faktura', 'VAT on payments received (cash basis, Ist-Besteuerung)'), type: 'switch' },
		{ key: 'section-bank', type: 'section', label: t('faktura', 'Bank account') },
		{ key: 'iban', label: 'IBAN' },
		{ key: 'bic', label: 'BIC' },
		{ key: 'bankName', label: t('faktura', 'Bank') },
		{ key: 'sepaCreditorId', label: t('faktura', 'SEPA creditor ID'), helper: t('faktura', 'Only for SEPA direct debits, e.g. AT12ZZZ00000000001') },
		{ key: 'section-files', type: 'section', label: t('faktura', 'Files') },
		{ key: 'receiptsFolder', label: t('faktura', 'Folder for invoices and receipts'), helper: t('faktura', 'In the files of the archive user, e.g. inside a team folder. Default: Faktura'), wide: true },
	]
}

/**
 *
 */
export function customerFields() {
	return [
		{ key: 'section-address', type: 'section', label: t('faktura', 'Address') },
		{ key: 'name', label: t('faktura', 'Name'), required: true, wide: true },
		{
			key: 'kind',
			label: t('faktura', 'Customer type'),
			type: 'select',
			required: true,
			options: [
				{ value: 'business', label: t('faktura', 'Business') },
				{ value: 'consumer', label: t('faktura', 'Consumer') },
				{ value: 'public', label: t('faktura', 'Public authority') },
			],
		},
		{ key: 'customerNumber', label: t('faktura', 'Customer number'), helper: t('faktura', 'Leave empty for the next number') },
		{ key: 'contactName', label: t('faktura', 'Contact person') },
		{ key: 'street', label: t('faktura', 'Street'), wide: true },
		{ key: 'postalCode', label: t('faktura', 'Postal code') },
		{ key: 'city', label: t('faktura', 'City') },
		{ key: 'countryCode', label: t('faktura', 'Country'), type: 'select', options: countryOptions(), required: true },
		{ key: 'section-contact', type: 'section', label: t('faktura', 'Contact') },
		{ key: 'email', label: t('faktura', 'E-mail'), type: 'email' },
		{ key: 'phone', label: t('faktura', 'Phone'), type: 'tel' },
		{ key: 'notes', label: t('faktura', 'Notes'), type: 'textarea' },
		{ key: 'section-tax', type: 'section', label: t('faktura', 'Tax and e-invoice') },
		{ key: 'vatId', label: t('faktura', 'VAT ID') },
		{ key: 'buyerReference', label: t('faktura', 'Buyer reference / Leitweg-ID'), helper: t('faktura', 'Leitweg-ID for German authorities, order reference (Auftragsreferenz) for Austrian ones') },
		{ key: 'peppolId', label: t('faktura', 'Peppol ID'), helper: t('faktura', 'Peppol participant ID as scheme:ID, e.g. 9915:ATU12345678. Empty: derived from the VAT ID where possible') },
		{ key: 'supplierNumber', label: t('faktura', 'Our supplier number'), helper: t('faktura', 'Supplier number the customer assigned to you, required for e-invoices to the Austrian federal administration') },
		{ key: 'section-payment', type: 'section', label: t('faktura', 'Payment') },
		{ key: 'paymentTermsDays', label: t('faktura', 'Payment terms (days)'), type: 'number', helper: t('faktura', 'Empty: 14 days') },
		{ key: 'debtorAccount', label: t('faktura', 'Debtor account'), helper: t('faktura', 'Only for personal debtor accounts in the accounting export; empty: assigned on the next export') },
	]
}

/** @param {{ vatRates: Array, units: object }} options */
export function articleFields(options) {
	return [
		{ key: 'name', label: t('faktura', 'Name'), required: true, wide: true },
		{ key: 'articleNumber', label: t('faktura', 'Article number') },
		{ key: 'unitPrice', label: t('faktura', 'Net unit price'), required: true, inputmode: 'decimal' },
		{
			key: 'unitCode',
			label: t('faktura', 'Unit'),
			type: 'select',
			required: true,
			options: Object.entries(options.units).map(([value, label]) => ({ value, label })),
		},
		{
			key: 'vatRateKey',
			label: t('faktura', 'VAT rate'),
			type: 'select',
			required: true,
			options: options.vatRates.map((r) => ({ value: r.key, label: r.label })),
		},
		{ key: 'description', label: t('faktura', 'Description'), type: 'textarea' },
	]
}
