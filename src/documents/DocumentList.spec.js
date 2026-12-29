// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DocumentList from './DocumentList.vue'
import { api } from '../api.js'
import { confirmAction } from '../confirm.js'
import { localToday } from '../documents.js'

const { mobile } = await vi.hoisted(async () => ({ mobile: (await import('vue')).ref(false) }))
vi.mock('@nextcloud/vue/composables/useIsMobile', () => ({ useIsMobile: () => mobile }))
vi.mock('../confirm.js', () => ({ confirmAction: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../api.js', () => ({
	api: {
		documents: { list: vi.fn(), create: vi.fn(), remove: vi.fn(() => Promise.resolve()), pdfUrl: () => '/pdf' },
		companies: { smallBusiness: vi.fn(() => Promise.resolve({ status: null })) },
	},
	errorText: (e) => e.message,
}))

enableAutoUnmount(afterEach)

const year = Number(localToday().slice(0, 4))
const invoice = (data) => ({ id: 1, type: 'invoice', status: 'final', number: 'RE-1', grossTotal: 10000, netTotal: 10000, paidTotal: 0, paymentStatus: 'open', currency: 'EUR', issueDate: year + '-01-01', dueDate: '2999-01-01', ...data })
const lastYear = invoice({ id: 2, number: 'RE-OLD', grossTotal: 50000, issueDate: (year - 1) + '-12-01', dueDate: (year - 1) + '-12-15' })

describe('DocumentList', () => {
	beforeEach(() => vi.clearAllMocks())

	it('counts open and overdue invoices of all years, the list follows the year', async () => {
		api.documents.list.mockResolvedValue([invoice(), lastYear])
		const wrapper = mount(DocumentList, { props: { companyId: 1, kind: 'invoices' } })
		await flushPromises()
		expect(wrapper.findAll('.kpi strong').map((k) => k.text().replace(',', '.'))).toEqual(['600.00 EUR', '500.00 EUR', '100.00 EUR'])
		expect(wrapper.text()).toContain('Open, all years')
		expect(wrapper.find('tbody').text()).not.toContain('RE-OLD')
		const overdue = wrapper.findAll('.chip').find((c) => c.text().startsWith('Past due'))
		expect(overdue.find('.chip__count').text()).toBe('1')
		await overdue.trigger('click')
		expect(wrapper.find('tbody').text()).toContain('RE-OLD')
		expect(wrapper.text()).toContain('Invoices of all years are shown here')
	})

	it('has a button for a new invoice only while the navigation is closed', async () => {
		const button = (w) => w.findAll('.document-list__header button').find((b) => b.text() === 'New invoice')
		api.documents.list.mockResolvedValue([invoice()])
		const wide = mount(DocumentList, { props: { companyId: 1, kind: 'invoices' } })
		await flushPromises()
		expect(button(wide)).toBeUndefined()
		mobile.value = true
		await flushPromises()
		api.documents.create.mockResolvedValue({ id: 9 })
		await button(wide).trigger('click')
		await flushPromises()
		expect(api.documents.create).toHaveBeenCalledWith(1, { type: 'invoice', lines: [] })
		expect(wide.emitted('open')).toEqual([[9, 'invoice']])
		mobile.value = false
	})

	it('marks overpaid invoices of all years, and offers the filter only then', async () => {
		api.documents.list.mockResolvedValue([invoice({ paymentStatus: 'paid', paidTotal: 10000, overpaid: 0 })])
		const plain = mount(DocumentList, { props: { companyId: 1, kind: 'invoices' } })
		await flushPromises()
		expect(plain.findAll('.chip').some((c) => c.text().startsWith('Overpaid'))).toBe(false)

		api.documents.list.mockResolvedValue([invoice(), { ...lastYear, paymentStatus: 'paid', paidTotal: 53000, overpaid: 3000 }])
		const wrapper = mount(DocumentList, { props: { companyId: 1, kind: 'invoices' } })
		await flushPromises()
		const chip = wrapper.findAll('.chip').find((c) => c.text().startsWith('Overpaid'))
		expect(chip.find('.chip__count').text()).toBe('1')
		await chip.trigger('click')
		expect(wrapper.find('tbody').text()).toContain('RE-OLD')
		expect(wrapper.find('tbody').text().replace(/,/g, '.')).toContain('30.00 EUR')
		expect(wrapper.find('tbody').text()).not.toContain('RE-1')
	})

	it('lists every kind of document of one customer, of all years', async () => {
		const customer = { id: 4, name: 'Huber GmbH', buyerReference: '04011000-1' }
		const quote = { id: 3, type: 'quote', status: 'sent', number: 'AN-1', grossTotal: 20000, netTotal: 20000, currency: 'EUR', issueDate: year + '-01-01', validUntil: '2999-01-01' }
		api.documents.list.mockResolvedValue([quote, invoice(), lastYear])
		const wrapper = mount(DocumentList, { props: { companyId: 1, kind: 'all', customer } })
		await flushPromises()
		expect(api.documents.list).toHaveBeenCalledWith(1, 'quote,order_confirmation,delivery_note,invoice,credit_note', undefined, 4)
		expect(wrapper.findAll('tbody tr')).toHaveLength(3)
		expect(wrapper.findAll('.kpi strong').map((k) => k.text().replace(',', '.'))).toEqual(['600.00 EUR', '500.00 EUR', '200.00 EUR'])
		expect(wrapper.findAll('.chip').map((c) => c.text())).not.toContain('Orders')
		await wrapper.findAll('.chip').find((c) => c.text() === 'Quotes').trigger('click')
		expect(wrapper.findAll('tbody tr')).toHaveLength(1)
		expect(wrapper.find('tbody a').attributes('href')).toBe('#/quotes/3')
		await wrapper.find('tbody tr').trigger('click')
		expect(wrapper.emitted('open')).toEqual([[3, 'quote']])

		api.documents.create.mockResolvedValue({ id: 9 })
		await wrapper.findAll('button').find((b) => b.text() === 'New invoice').trigger('click')
		await flushPromises()
		expect(api.documents.create).toHaveBeenCalledWith(1, { type: 'invoice', lines: [], customerId: 4, buyerReference: '04011000-1' })
		await wrapper.setProps({ customer: { ...customer, archived: true } })
		expect(wrapper.findAll('button').some((b) => b.text() === 'New invoice')).toBe(false)
	})

	it('asks before a draft is deleted', async () => {
		const draft = invoice({ status: 'draft', number: null, revision: 'r1' })
		api.documents.list.mockResolvedValue([draft])
		const wrapper = mount(DocumentList, { props: { companyId: 1, kind: 'invoices' } })
		await flushPromises()
		confirmAction.mockResolvedValueOnce(false).mockResolvedValueOnce(true)
		await wrapper.vm.$.setupState.removeDraft(draft)
		expect(api.documents.remove).not.toHaveBeenCalled()
		await wrapper.vm.$.setupState.removeDraft(draft)
		expect(api.documents.remove).toHaveBeenCalledTimes(1)
	})

	it('does not show invoices that arrive late under "Quotes"', async () => {
		const answers = {}
		api.documents.list.mockImplementation((id, type) => new Promise((resolve) => {
			answers[type] = resolve
		}))
		const wrapper = mount(DocumentList, { props: { companyId: 1, kind: 'invoices' } })
		await wrapper.setProps({ kind: 'quotes' })
		answers.quote([])
		answers['invoice,credit_note']([invoice()])
		await flushPromises()
		expect(wrapper.text()).toContain('No quotes yet')
		expect(wrapper.text()).not.toContain('RE-1')
	})
})
