// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import CustomerPage from './CustomerPage.vue'
import { api } from '../api.js'
import { state } from '../store.js'

vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../api.js', () => ({
	api: { customers: { get: vi.fn(), update: vi.fn() } },
	errorText: (e) => e.message,
}))

enableAutoUnmount(afterEach)

const EntityDialog = { name: 'EntityDialog', props: ['modelValue', 'buttons', 'errors'], emits: ['update:modelValue', 'submit'], template: '<div />' }
const DocumentList = { name: 'DocumentList', props: ['companyId', 'kind', 'customer'], template: '<div />' }
const customer = { id: 4, name: 'Huber GmbH', customerNumber: 'K-1', street: 'Weg 1', postalCode: '1010', city: 'Wien', countryCode: 'AT', email: 'office@example.com', notes: 'Ruft lieber an' }

/** @param {string} role of the user */
async function open(role = 'owner') {
	state.companies = [{ id: 1, name: 'A', role }]
	state.companyId = 1
	const wrapper = mount(CustomerPage, { props: { companyId: 1, id: 4 }, global: { stubs: { EntityDialog, DocumentList } } })
	await flushPromises()
	return wrapper
}

describe('CustomerPage', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		api.customers.get.mockResolvedValue(customer)
	})

	it('shows the contact details and the documents of the customer', async () => {
		const wrapper = await open()
		expect(api.customers.get).toHaveBeenCalledWith(1, 4)
		expect(wrapper.find('h2').text()).toBe('Huber GmbH')
		expect(wrapper.text()).toContain('1010 Wien, AT')
		expect(wrapper.text()).toContain('Ruft lieber an')
		expect(wrapper.find('a[href="mailto:office@example.com"]').exists()).toBe(true)
		expect(wrapper.findAll('dt').map((d) => d.text())).not.toContain('Phone')
		expect(wrapper.findComponent(DocumentList).props()).toEqual({ companyId: 1, kind: 'all', customer })
	})

	it('saves changes, and keeps the dialog open with the errors', async () => {
		const wrapper = await open()
		await wrapper.findAll('button').find((b) => b.text() === 'Edit customer').trigger('click')
		const dialog = wrapper.findComponent(EntityDialog)
		api.customers.update.mockRejectedValueOnce(Object.assign(new Error('Invalid'), { fields: { name: 'Required' } }))
		dialog.vm.$emit('submit')
		await flushPromises()
		expect(dialog.props('errors')).toEqual({ name: 'Required' })
		api.customers.update.mockResolvedValueOnce({ ...customer, name: 'Huber KG' })
		dialog.vm.$emit('submit')
		await flushPromises()
		expect(wrapper.findComponent(EntityDialog).exists()).toBe(false)
		expect(wrapper.find('h2').text()).toBe('Huber KG')
	})

	it('offers a viewer nothing to save', async () => {
		const wrapper = await open('viewer')
		await wrapper.findAll('button').find((b) => b.text() === 'Details').trigger('click')
		expect(wrapper.findComponent(EntityDialog).props('buttons').map((b) => b.label)).toEqual(['Close'])
	})

	it('says why a customer cannot be shown', async () => {
		api.customers.get.mockRejectedValue(new Error('Not found'))
		const wrapper = await open()
		expect(wrapper.text()).toContain('Not found')
		expect(wrapper.findComponent(DocumentList).exists()).toBe(false)
	})
})
