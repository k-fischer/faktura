// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { daysBetween, listStatus, openCents } from './documents.js'

const invoice = (extra) => ({ type: 'invoice', status: 'final', paymentStatus: 'open', dueDate: '2026-12-24', grossTotal: 10000, paidTotal: 0, ...extra })

describe('daysBetween', () => {
	it('counts calendar days', () => {
		expect(daysBetween('2026-12-10', '2026-12-24')).toBe(14)
		expect(daysBetween('2026-12-24', '2026-12-10')).toBe(-14)
		expect(daysBetween('2026-03-28', '2026-03-30')).toBe(2)
	})
})

describe('listStatus', () => {
	it('shows drafts and quote states as they are', () => {
		expect(listStatus(invoice({ status: 'draft' }), '2026-12-10').key).toBe('draft')
		expect(listStatus({ type: 'quote', status: 'accepted' }, '2026-12-10').key).toBe('accepted')
	})
	it('tells open invoices when they are due', () => {
		const s = listStatus(invoice(), '2026-12-10')
		expect(s.key).toBe('open')
		expect(s.label).toContain('14')
		expect(listStatus(invoice(), '2026-12-24').key).toBe('open')
	})
	it('marks invoices past their due date as overdue', () => {
		const s = listStatus(invoice({ paymentStatus: 'partial' }), '2026-12-27')
		expect(s.key).toBe('overdue')
		expect(s.label).toContain('3')
	})
	it('shows paid invoices as paid, even when past due', () => {
		expect(listStatus(invoice({ paymentStatus: 'paid' }), '2027-02-01').key).toBe('paid')
	})
	it('treats credit notes as issued documents without payment state', () => {
		expect(listStatus(invoice({ type: 'credit_note' }), '2027-02-01').key).toBe('final')
	})
})

describe('openCents', () => {
	it('is the unpaid rest of final invoices only', () => {
		expect(openCents(invoice({ paidTotal: 2500 }))).toBe(7500)
		expect(openCents(invoice({ status: 'draft' }))).toBe(0)
		expect(openCents(invoice({ type: 'credit_note' }))).toBe(0)
	})
})
