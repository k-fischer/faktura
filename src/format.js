// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { getCanonicalLocale } from '@nextcloud/l10n'

/**
 * Formats a decimal string ("1234.5") for display without going through
 * floating point, so large or precise values are shown exactly.
 *
 * @param {string} value decimal string with "." as separator
 * @param {number} minDecimals pad to at least this many decimals
 * @param {string} locale BCP 47 locale for separators
 */
export function formatDecimal(value, minDecimals = 2, locale = getCanonicalLocale()) {
	if (value === null || value === undefined || value === '') {
		return ''
	}
	const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(String(value))
	if (!match) {
		return String(value)
	}
	const [, sign, int, frac = ''] = match
	const parts = new Intl.NumberFormat(locale).formatToParts(11111.1)
	const group = parts.find((p) => p.type === 'group')?.value ?? ','
	const decimal = parts.find((p) => p.type === 'decimal')?.value ?? '.'
	const grouped = int.replace(/\B(?=(\d{3})+(?!\d))/g, group)
	const fraction = frac.replace(/0+$/, '').padEnd(minDecimals, '0')
	return sign + grouped + (fraction ? decimal + fraction : '')
}
