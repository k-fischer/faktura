// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Whether sending cannot work with this mail server status.
 *
 * @param {{state: string}|null} status from the server
 * @return {boolean}
 */
export function mailBlocked(status) {
	return status?.state === 'missing' || status?.state === 'disabled'
}
