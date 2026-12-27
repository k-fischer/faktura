// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import ExpenseDialog from './ExpenseDialog.vue'
import { api } from '../api.js'

vi.mock('../api.js', async (original) => ({ ...await original(), api: { bank: { expenses: vi.fn(), assignExpense: vi.fn() } } }))

enableAutoUnmount(afterEach)

/** @param {object[]} expenses recorded ones that fit */
async function open(expenses) {
	api.bank.expenses.mockResolvedValue(expenses)
	const wrapper = mount(ExpenseDialog, {
		props: { companyId: 1, entry: { id: 7, amount: -11880, currency: 'EUR', bookingDate: '2026-12-10', counterpartyName: 'Hosting GmbH' } },
		global: { stubs: { NcDialog: { name: 'NcDialog', props: ['name', 'buttons'], template: '<div><slot /></div>' } } },
	})
	await flushPromises()
	return { wrapper, create: () => wrapper.findComponent({ name: 'NcDialog' }).props('buttons')[1] }
}

const booked = { id: 3, number: 'A-3', status: 'booked', supplierName: 'Hosting GmbH', receiptDate: '2026-12-01', paidOn: null, unpaid: true, grossTotal: 11880, currency: 'EUR', discount: 0, leavesOpen: 0 }

it('assigns a recorded expense, a new one is only the second choice', async () => {
	api.bank.assignExpense.mockResolvedValue({ expenseId: 3 })
	const { wrapper, create } = await open([booked])
	expect(wrapper.text()).toContain('A-3')
	expect(create().variant).toBe('secondary')
	await wrapper.find('.debit__list button').trigger('click')
	await flushPromises()
	expect(api.bank.assignExpense).toHaveBeenCalledWith(1, 7, 3)
	expect(wrapper.emitted('assigned')).toEqual([[null]])
})

it('says when no recorded expense fits', async () => {
	const { wrapper, create } = await open([])
	expect(wrapper.text()).toContain('None of the recorded expenses fits this amount.')
	expect(create().variant).toBe('primary')
})
