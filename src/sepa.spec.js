// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { defaultSelection, formatIban, returnReasonLabel, selectedTotal } from './sepa.js'

const items = [
	{ documentId: 1, dueDate: '2026-12-10', openAmount: 12000, blockedReason: null },
	{ documentId: 2, dueDate: '2026-12-31', openAmount: 6000, blockedReason: null },
	{ documentId: 3, dueDate: null, openAmount: 500, blockedReason: null },
	{ documentId: 4, dueDate: '2026-12-01', openAmount: 100, blockedReason: 'revoked' },
]

describe('sepa', () => {
	it('preselects collectible invoices due by the collection date', () => {
		expect(defaultSelection(items, '2026-12-14')).toEqual([1, 3])
	})

	it('sums the selected open amounts', () => {
		expect(selectedTotal(items, [1, 2])).toBe(18000)
		expect(selectedTotal(items, [])).toBe(0)
	})

	it('groups an IBAN in blocks of four', () => {
		expect(formatIban('AT611904300234573201')).toBe('AT61 1904 3002 3457 3201')
		expect(formatIban('')).toBe('')
	})
})

describe('returnReasonLabel', () => {
	it('shows code and text', () => {
		expect(returnReasonLabel('MD06')).toBe('MD06 – Refund requested by the debtor')
	})
	it('keeps unknown codes and ignores empty ones', () => {
		expect(returnReasonLabel('XY99')).toBe('XY99')
		expect(returnReasonLabel(null)).toBe('')
	})
})
