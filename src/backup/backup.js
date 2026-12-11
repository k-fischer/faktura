// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { n, t } from '@nextcloud/l10n'

/**
 * Fields of the backup settings form.
 *
 * @param {string} defaultFolder folder used when none is entered
 * @return {object[]}
 */
export function backupFields(defaultFolder) {
	return [
		{ key: 'enabled', label: t('faktura', 'Back up automatically'), type: 'switch' },
		{
			key: 'interval',
			label: t('faktura', 'How often'),
			type: 'select',
			required: true,
			options: [
				{ value: 'daily', label: t('faktura', 'Daily') },
				{ value: 'weekly', label: t('faktura', 'Weekly') },
				{ value: 'monthly', label: t('faktura', 'Monthly') },
			],
		},
		{
			key: 'folder',
			label: t('faktura', 'Target folder'),
			helper: t('faktura', 'In the files of the user who holds the archive. Empty: {folder}', { folder: defaultFolder }),
		},
		{
			key: 'keep',
			label: t('faktura', 'Backups to keep'),
			type: 'number',
			helper: t('faktura', 'Older backups go to the trash bin. 0 keeps all of them.'),
		},
	]
}

/**
 * File size for people.
 *
 * @param {number|null} bytes size
 * @return {string}
 */
export function formatSize(bytes) {
	if (bytes === null || bytes === undefined) {
		return ''
	}
	const units = ['B', 'KB', 'MB', 'GB']
	let value = bytes
	let unit = 0
	while (value >= 1024 && unit < units.length - 1) {
		value /= 1024
		unit++
	}
	return `${unit === 0 ? value : value.toFixed(1).replace('.', ',')} ${units[unit]}`
}

/**
 * Summary of a backup check.
 *
 * @param {object} result from the server
 * @return {string}
 */
export function verifySummary(result) {
	if (!result.ok) {
		return t('faktura', 'The backup is damaged or incomplete.')
	}
	return t('faktura', 'The backup is complete and intact.') + ' '
		+ n('faktura', '%n record', '%n records', result.rows) + ', '
		+ n('faktura', '%n file', '%n files', result.files) + '.'
}
