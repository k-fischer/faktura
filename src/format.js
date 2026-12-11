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

/** @param {Date} d local date @return {string} "YYYY-MM-DD" */
function isoDate(d) {
	return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-')
}

/** @param {string} iso "YYYY-MM-DD" @return {Date} local midnight */
function parseIso(iso) {
	const [y, m, d] = iso.split('-').map(Number)
	return new Date(y, m - 1, d)
}

/**
 * @param {string} iso "YYYY-MM-DD"
 * @param {number} days to add
 * @return {string} "YYYY-MM-DD"
 */
export function addDays(iso, days) {
	const d = parseIso(iso)
	d.setDate(d.getDate() + days)
	return isoDate(d)
}

/**
 * @param {string} iso "YYYY-MM-DD" or empty
 * @param {string} locale BCP 47 locale
 * @return {string} the date in the user's notation, e.g. 25.12.2026
 */
export function formatDate(iso, locale = getCanonicalLocale()) {
	if (!/^\d{4}-\d{2}-\d{2}$/.test(iso ?? '')) {
		return ''
	}
	return parseIso(iso).toLocaleDateString(locale, { day: '2-digit', month: '2-digit', year: 'numeric' })
}

/**
 * Service period presets for the document editor
 *
 * @param {string} preset "lastMonth", "thisMonth" or "today"
 * @param {string} today "YYYY-MM-DD"
 * @return {string[]} [from, to] as "YYYY-MM-DD"
 */
export function periodPreset(preset, today) {
	const d = parseIso(today)
	if (preset === 'lastMonth') {
		return [isoDate(new Date(d.getFullYear(), d.getMonth() - 1, 1)), isoDate(new Date(d.getFullYear(), d.getMonth(), 0))]
	}
	if (preset === 'thisMonth') {
		return [isoDate(new Date(d.getFullYear(), d.getMonth(), 1)), isoDate(new Date(d.getFullYear(), d.getMonth() + 1, 0))]
	}
	return [today, today]
}

/**
 * Decimal from the API ("38.4") as the user types it ("38,4" in German),
 * without grouping so it parses back unchanged.
 *
 * @param {string|null} value decimal string with "." as separator
 * @param {string} locale BCP 47 locale
 * @return {string}
 */
export function inputDecimal(value, locale = getCanonicalLocale()) {
	if (value === null || value === undefined) {
		return ''
	}
	const decimal = new Intl.NumberFormat(locale).formatToParts(1.5).find((p) => p.type === 'decimal')?.value ?? '.'
	return String(value).replace('.', decimal)
}

/**
 * Up to two initials of a name, for avatars
 *
 * @param {string|null} name person or company name
 * @return {string}
 */
export function initials(name) {
	return (name ?? '').split(/\s+/).filter((w) => /^\p{L}/u.test(w)).slice(0, 2).map((w) => w[0].toUpperCase()).join('') || '?'
}
