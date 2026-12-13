// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { connectionState, errorHint, resultSummary } from './banksync.js'

describe('bank sync helpers', () => {
	it('summarises a sync', () => {
		expect(resultSummary(null)).toBe('')
		expect(resultSummary({ errorKind: 'expired' })).toBe('')
		expect(resultSummary({ imported: 5, booked: 3, review: 1, pending: 0 })).toBe('5 new transactions, 3 booked automatically, 1 payment to review')
		expect(resultSummary({ imported: 0, booked: 0, review: 0, pending: 2 })).toBe('0 new transactions, 2 pending, come once booked')
	})

	it('describes the state of a connection', () => {
		const now = 1_800_000_000
		expect(connectionState({ status: 'pending', authorizing: true }, now).type).toBe('info')
		expect(connectionState({ status: 'expired' }, now)).toEqual({ text: 'Access expired, connect again', type: 'error' })
		expect(connectionState({ status: 'active', validUntil: now - 1 }, now).type).toBe('error')
		expect(connectionState({ status: 'active', validUntil: now + 5 * 86400, expiresSoon: true }, now).type).toBe('warning')
		expect(connectionState({ status: 'active', validUntil: now + 100 * 86400, expiresSoon: false }, now).type).toBe('success')
	})

	it('explains errors', () => {
		expect(errorHint('expired')).toContain('Connect the bank again')
		expect(errorHint('something')).toContain('Nextcloud log')
	})
})
