// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { n, t } from '@nextcloud/l10n'

/**
 * Explanation of a failed request to the bank data provider, by the error
 * kind the server reports.
 *
 * @param {string|null} kind credentials, expired, rate_limit, redirect, bank, connect, access, authorization, internal
 * @return {string}
 */
export function errorHint(kind) {
	switch (kind) {
		case 'credentials':
			return t('faktura', 'Enable Banking refused the access. Check the application ID and the private key, and whether the application is active.')
		case 'expired':
			return t('faktura', 'The bank access has expired or was revoked. Connect the bank again.')
		case 'rate_limit':
			return t('faktura', 'The bank allows only a few requests a day. Try again later.')
		case 'redirect':
			return t('faktura', 'The redirect URL is not registered for the application. Add it in the Enable Banking control panel.')
		case 'bank':
			return t('faktura', 'The bank answered with an error. Try again later.')
		case 'connect':
			return t('faktura', 'Enable Banking cannot be reached from this Nextcloud.')
		case 'access':
			return t('faktura', 'The user who connected the bank no longer has write access to the company.')
		case 'authorization':
			return t('faktura', 'The login at the bank was not completed.')
		default:
			return t('faktura', 'The bank sync failed. Details are in the Nextcloud log.')
	}
}

/**
 * Short summary of the last sync, e.g. "5 new, 3 booked automatically, 2 to review".
 *
 * @param {object|null} result lastResult of a connection
 * @return {string}
 */
export function resultSummary(result) {
	if (!result || result.imported === undefined) {
		return ''
	}
	const parts = [n('faktura', '%n new transaction', '%n new transactions', result.imported)]
	if (result.booked) {
		parts.push(n('faktura', '%n booked automatically', '%n booked automatically', result.booked))
	}
	if (result.review) {
		parts.push(n('faktura', '%n payment to review', '%n payments to review', result.review))
	}
	if (result.pending) {
		parts.push(n('faktura', '%n pending, comes once booked', '%n pending, come once booked', result.pending))
	}
	return parts.join(', ')
}

/**
 * State of a connection for people.
 *
 * @param {object} c connection
 * @param {number} now unix time
 * @return {{ text: string, type: 'success'|'warning'|'error'|'info' }}
 */
export function connectionState(c, now = Date.now() / 1000) {
	if (c.status === 'pending') {
		return { text: c.authorizing ? t('faktura', 'Waiting for the login at the bank') : t('faktura', 'Not connected'), type: 'info' }
	}
	if (c.status === 'failed') {
		return { text: t('faktura', 'Connection failed'), type: 'error' }
	}
	if (c.status === 'expired' || (c.validUntil && c.validUntil <= now)) {
		return { text: t('faktura', 'Access expired, connect again'), type: 'error' }
	}
	if (!c.validUntil) {
		return { text: t('faktura', 'Connected'), type: 'success' }
	}
	const days = Math.max(0, Math.ceil((c.validUntil - now) / 86400))
	const until = formatDate(c.validUntil)
	if (c.expiresSoon) {
		return { text: n('faktura', 'Access expires in %n day ({date})', 'Access expires in %n days ({date})', days, { date: until }), type: 'warning' }
	}
	return { text: t('faktura', 'Connected until {date}', { date: until }), type: 'success' }
}

/**
 * @param {number} seconds unix time
 * @return {string}
 */
export function formatDate(seconds) {
	return new Date(seconds * 1000).toLocaleDateString(undefined, { dateStyle: 'medium' })
}

/**
 * Fields of the settings form.
 *
 * @return {object[]}
 */
export function settingsFields() {
	return [
		{ key: 'enabled', label: t('faktura', 'Fetch bank transactions automatically'), type: 'switch' },
		{ key: 'autoMatch', label: t('faktura', 'Book clear payments on invoices automatically'), type: 'switch' },
		{
			key: 'applicationId',
			label: t('faktura', 'Enable Banking application ID'),
			helper: t('faktura', 'Shown in the Enable Banking control panel, e.g. cf589be3-3755-465b-a8df-a90a16a31403'),
		},
		{
			key: 'initialDays',
			label: t('faktura', 'First fetch: days back'),
			type: 'number',
			helper: t('faktura', 'Many banks give older transactions only right after the login.'),
		},
	]
}
