// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { n, t } from '@nextcloud/l10n'
import { domesticVatCases } from './expenses.js'

/**
 * Account keys of the booking export, grouped for the settings form.
 *
 * @param {object} accounts key => account number of the chosen chart
 * @param {Array<{key: string, label: string}>} categories expense categories
 * @return {Array<{title: string, items: Array<{key: string, label: string, hint?: string}>}>} groups
 */
export function accountGroups(accounts, categories) {
	const label = new Map(categories.map((c) => [c.key, c.label]))
	const groups = [
		{ title: t('faktura', 'Money and receivables'), items: [] },
		{ title: t('faktura', 'Revenue'), items: [] },
		{ title: t('faktura', 'Expenses'), items: [] },
		{ title: t('faktura', 'Tax keys'), items: [] },
	]
	for (const key of Object.keys(accounts)) {
		if (key.startsWith('bad_debts_')) {
			const rate = key.slice(10).replace('_', ',')
			groups[2].items.push({ key, label: rate === '0' ? t('faktura', 'Uncollectible invoices without VAT') : t('faktura', 'Uncollectible invoices {rate} %', { rate }) })
		} else if (key.startsWith('revenue_')) {
			groups[1].items.push({ key, label: revenueLabel(key.slice(8)) })
		} else if (key.startsWith('discount_')) {
			groups[1].items.push({ key, label: discountLabel(key.slice(9)), hint: t('faktura', 'Empty: revenue account') })
		} else if (key === 'fixed_assets') {
			groups[2].items.push({ key, label: t('faktura', 'Fixed assets (from the asset register)') })
		} else if (key.startsWith('expense_')) {
			groups[2].items.push({ key, label: label.get(key.slice(8)) ?? key.slice(8) })
		} else if (key.startsWith('bu_input_')) {
			groups[3].items.push({ key, label: t('faktura', 'BU key input tax {rate} %', { rate: key.slice(9).replace('_', ',') }) })
		} else if (key.startsWith('bu_')) {
			groups[3].items.push({ key, label: owedKeyLabel(key) })
		} else {
			groups[0].items.push({ key, label: baseLabel(key) })
		}
	}
	return groups.filter((g) => g.items.length)
}

/** @param {string} key tax key for VAT the company owes itself, "bu_service_eu_no_input_19" */
function owedKeyLabel(key) {
	const [, vatCase, noInput, rate] = key.match(/^bu_(.+?)_(no_input_)?(\d.*)$/)
	const params = { rate: rate.replace('_', ',') }
	const label = {
		service_eu: t('faktura', 'BU key service from the EU {rate} %', params),
		service_non_eu: t('faktura', 'BU key service from outside the EU {rate} %', params),
		goods_eu: t('faktura', 'BU key goods from the EU {rate} %', params),
	}[vatCase] ?? t('faktura', 'BU key {what} {rate} %', { ...params, what: domesticVatCases('DE')[vatCase] ?? vatCase })
	return noInput ? t('faktura', '{key}, not deductible', { key: label }) : label
}

/** @param {string} key account key without prefix */
function baseLabel(key) {
	return {
		debtors: t('faktura', 'Debtors (collective account)'),
		creditors: t('faktura', 'Creditors (collective account, for expenses booked before they are paid)'),
		bank: t('faktura', 'Bank'),
		cash: t('faktura', 'Cash'),
		private: t('faktura', 'Private withdrawals'),
		private_deposit: t('faktura', 'Private deposits'),
		cash_transit: t('faktura', 'Cash in transit (cash book)'),
		cash_surplus: t('faktura', 'Cash surplus (cash count)'),
		cash_shortage: t('faktura', 'Cash shortage (cash count)'),
		import_vat_customs: t('faktura', 'Import VAT paid to the customs office'),
		import_vat_account: t('faktura', 'Import VAT booked to the account at the tax office (KZ 083)'),
	}[key] ?? key
}

/** @param {string} key rate or VAT case */
function revenueLabel(key) {
	if (/^\d+(_\d+)?$/.test(key)) {
		return t('faktura', 'Revenue {rate} %', { rate: key.replace('_', ',') })
	}
	return {
		ic_supply: t('faktura', 'Intra-community supplies'),
		export: t('faktura', 'Exports (third countries)'),
		rc_eu: t('faktura', 'EU services (reverse charge)'),
		rc_domestic: t('faktura', 'Domestic reverse charge'),
		small_business: t('faktura', 'Small business revenue'),
		exempt: t('faktura', 'Tax-exempt revenue'),
		zero_rate: t('faktura', 'Revenue 0 % (zero rate, § 12 (3) UStG)'),
		not_taxable: t('faktura', 'Not taxable here'),
	}[key] ?? key
}

/** @param {string} key rate or VAT case of a cash discount granted */
function discountLabel(key) {
	return /^\d+(_\d+)?$/.test(key)
		? t('faktura', 'Cash discounts granted {rate} %', { rate: key.replace('_', ',') })
		: t('faktura', 'Cash discounts granted: {what}', { what: revenueLabel(key) })
}

/**
 * Text of an export warning.
 *
 * @param {{code: string, document: string}} w warning
 */
export function exportWarning(w) {
	if (w.code === 'no_revenue_account') {
		return t('faktura', '{document}: no revenue account for this rate, the line is missing in the export.', { document: w.document })
	}
	if (w.code === 'no_tax_key') {
		return t('faktura', '{document}: no tax key for this rate. The input tax is missing in the DATEV file, please tell your tax advisor.', { document: w.document })
	}
	if (w.code === 'foreign_vat_rate') {
		return t('faktura', '{document}: this is not an Austrian VAT rate. VAT of another country cannot be deducted as input tax in Austria. Exception: 19 % in Jungholz and Mittelberg.', { document: w.document })
	}
	if (w.code === 'overpaid') {
		return t('faktura', '{document}: paid beyond the invoice without VAT (reminder fees, interest, or paid back too much). It stays open on the customer account.', { document: w.document })
	}
	if (w.code === 'overpaid_vat') {
		return t('faktura', '{document}: paid too much, or paid back (negative), with the VAT in it. The VAT return contains this VAT, the export does not: the amount stays open on the customer account.', { document: w.document })
	}
	if (w.code === 'vat_when_refunded') {
		return t('faktura', '{document}: the customer had already paid the invoice. This file has the credit note on its own date, but its VAT counts in the month in which the money is paid back, as in the VAT return. Please tell your tax advisor.', { document: w.document })
	}
	if (w.code === 'reverse_charge') {
		return t('faktura', '{document}: bought without VAT from abroad or from a subcontractor, but the expense does not say who owes the VAT. If your company owes it (reverse charge), please reverse the expense and enter it again with the VAT case.', { document: w.document })
	}
	if (w.code === 'debtors_to_assign') {
		return n('faktura', '%n customer gets a personal debtor account with this export.', '%n customers get a personal debtor account with this export.', Number(w.document))
	}
	if (w.code === 'debtors_assigned') {
		return n('faktura', '%n customer got a personal debtor account.', '%n customers got a personal debtor account.', Number(w.document))
	}
	if (w.code === 'debtor_length') {
		return t('faktura', 'Debtor account {account}: DATEV expects personal accounts with one digit more than the G/L account length.', { account: w.document })
	}
	if (w.code === 'receipt_missing') {
		return t('faktura', '{document}: no receipt file, the booking has no receipt image.', { document: w.document })
	}
	if (w.code === 'creditors_to_assign') {
		return n('faktura', '%n supplier gets a personal creditor account with this export.', '%n suppliers get a personal creditor account with this export.', Number(w.document))
	}
	if (w.code === 'creditors_assigned') {
		return n('faktura', '%n supplier got a personal creditor account.', '%n suppliers got a personal creditor account.', Number(w.document))
	}
	if (w.code === 'creditor_length') {
		return t('faktura', 'Creditor account {account}: DATEV expects personal accounts with one digit more than the G/L account length.', { account: w.document })
	}
	return `${w.document}: ${w.code}`
}
