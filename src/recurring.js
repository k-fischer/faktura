// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

/** @return {Array<{value: string, label: string}>} */
export function frequencyOptions() {
	return [
		{ value: 'weekly', label: t('faktura', 'Weekly') },
		{ value: 'monthly', label: t('faktura', 'Monthly') },
		{ value: 'quarterly', label: t('faktura', 'Quarterly') },
		{ value: 'halfyearly', label: t('faktura', 'Every six months') },
		{ value: 'yearly', label: t('faktura', 'Yearly') },
	]
}

/** @return {Array<{value: string, label: string}>} */
export function modeOptions() {
	return [
		{ value: 'draft', label: t('faktura', 'Create a draft for me to check') },
		{ value: 'finalize', label: t('faktura', 'Create and finalize') },
		{ value: 'send', label: t('faktura', 'Create, finalize and send to the customer') },
	]
}

/** @param {string} value frequency key */
export function frequencyLabel(value) {
	return frequencyOptions().find((o) => o.value === value)?.label ?? value
}

/** @param {string} value mode key */
export function modeLabel(value) {
	return modeOptions().find((o) => o.value === value)?.label ?? value
}
