// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

/**
 * Whether sending cannot work with this mail server status.
 *
 * @param {{state: string}|null} status from the server
 * @return {boolean}
 */
export function mailBlocked(status) {
	return status?.state === 'missing' || status?.state === 'disabled'
}

const PORTS = {
	smtp: { ssl: 465, starttls: 587, none: 25 },
	imap: { ssl: 993, starttls: 143, none: 143 },
}

/**
 * Usual port of a protocol with an encryption.
 *
 * @param {'smtp'|'imap'} protocol protocol
 * @param {string} security ssl, starttls or none
 * @return {number}
 */
export function defaultPort(protocol, security) {
	return PORTS[protocol][security] ?? PORTS[protocol].ssl
}

/**
 * Likely SMTP server for an IMAP server: imap.example.org -> smtp.example.org.
 *
 * @param {string} imapHost IMAP server
 * @return {string}
 */
export function smtpHostFor(imapHost) {
	return (imapHost ?? '').replace(/^(imap|imaps|mail)\./i, 'smtp.')
}

/**
 * Explanation of a failed connection test, by the error kind of the server.
 *
 * @param {string|null} kind connect, tls, login, rejected, protocol, folder, imap_*
 * @param {string} folder configured sent folder
 * @return {string}
 */
export function testFailureText(kind, folder) {
	switch (kind) {
		case 'connect':
			return t('faktura', 'The SMTP server cannot be reached. Check the server name and port.')
		case 'tls':
			return t('faktura', 'The encrypted connection to the SMTP server failed. Check the encryption setting; for servers with their own certificate turn off "Verify certificate".')
		case 'login':
			return t('faktura', 'The SMTP server refused the login. Check user name and password; many providers need an app password for this.')
		case 'rejected':
			return t('faktura', 'The SMTP server did not accept the test e-mail. Often the sender address does not belong to the account.')
		case 'imap_mailbox':
			return t('faktura', 'Sending works, but the copy could not be stored in the folder "{folder}".', { folder })
		case 'imap_connect':
		case 'imap_tls':
			return t('faktura', 'Sending works, but the IMAP server for the sent folder cannot be reached. Check its server name, port and encryption.')
		case 'imap_login':
			return t('faktura', 'Sending works, but the IMAP server refused the login for the sent folder.')
		default:
			return t('faktura', 'The test failed.')
	}
}

/**
 * Fields of the sender account form.
 *
 * @param {object|null} form current values
 * @param {boolean} hasPassword a password is stored or taken over
 * @param {string[]} folders IMAP folders from the last test
 * @return {object[]}
 */
export function mailAccountFields(form, hasPassword, folders = []) {
	const security = [
		{ value: 'ssl', label: t('faktura', 'SSL/TLS') },
		{ value: 'starttls', label: t('faktura', 'STARTTLS') },
		{ value: 'none', label: t('faktura', 'None (not recommended)') },
	]
	const fields = [
		{ key: 'section-sender', type: 'section', label: t('faktura', 'Sender') },
		{ key: 'fromAddress', label: t('faktura', 'Sender address'), type: 'email', required: true },
		{ key: 'fromName', label: t('faktura', 'Sender name (empty: company name)') },
		{ key: 'section-smtp', type: 'section', label: t('faktura', 'SMTP server (outgoing mail)') },
		{ key: 'host', label: t('faktura', 'SMTP server'), required: true, helper: t('faktura', 'e.g. smtp.example.org') },
		{ key: 'port', label: t('faktura', 'Port'), type: 'number', helper: t('faktura', 'Usually 587 with STARTTLS, 465 with SSL/TLS.') },
		{ key: 'security', label: t('faktura', 'Encryption'), type: 'select', required: true, options: security },
		{ key: 'username', label: t('faktura', 'User name'), required: true, helper: t('faktura', 'Usually the full e-mail address.') },
		{
			key: 'password',
			label: hasPassword ? t('faktura', 'Password (leave empty to keep it)') : t('faktura', 'Password'),
			type: 'password',
			required: !hasPassword,
			helper: t('faktura', 'Stored encrypted; it is never shown again.'),
		},
		{ key: 'verifyCertificate', label: t('faktura', 'Verify certificate'), type: 'switch' },
		{ key: 'section-sent', type: 'section', label: t('faktura', 'Sent folder') },
		{ key: 'saveSent', label: t('faktura', 'Store a copy in the sent folder of the mailbox (IMAP)'), type: 'switch' },
	]
	if (form?.saveSent) {
		fields.push(
			{ key: 'imapHost', label: t('faktura', 'IMAP server'), required: true, helper: t('faktura', 'e.g. imap.example.org') },
			{ key: 'imapPort', label: t('faktura', 'Port'), type: 'number', helper: t('faktura', 'Usually 993 with SSL/TLS, 143 with STARTTLS.') },
			{ key: 'imapSecurity', label: t('faktura', 'Encryption'), type: 'select', required: true, options: security },
			folders.length
				? { key: 'sentFolder', label: t('faktura', 'Folder for sent e-mails'), type: 'select', required: true, options: [...new Set([...folders, form.sentFolder].filter(Boolean))].map((f) => ({ value: f, label: f })) }
				: { key: 'sentFolder', label: t('faktura', 'Folder for sent e-mails'), required: true, helper: t('faktura', 'Often "Sent" or "Gesendet". The test lists the folders of the mailbox.') },
		)
	}
	return fields
}
