// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import DeleteCompany from './DeleteCompany.vue'
import { api, ApiError } from '../api.js'

vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../api.js', async (original) => ({ ...await original(), api: { companies: { deletion: vi.fn(), remove: vi.fn() } } }))

enableAutoUnmount(afterEach)

/** @param {object} data differs from an empty company */
async function open(data = {}) {
	api.companies.deletion.mockResolvedValue({ invoices: 0, expenses: 0, cashEntries: 0, retentionYears: 7, backupFolder: 'Faktura/Sicherungen', archiveUser: null, otherMembers: 0, ...data })
	const wrapper = mount(DeleteCompany, {
		props: { company: { id: 5, name: 'Test & Co' } },
		global: { stubs: { NcDialog: { name: 'NcDialog', props: ['name', 'buttons'], template: '<div class="dialog"><slot /></div>' } } },
	})
	await wrapper.find('button').trigger('click')
	await flushPromises()
	return { wrapper, action: () => wrapper.findComponent({ name: 'NcDialog' }).props('buttons')[1] }
}

it('deletes only after the name was entered', async () => {
	api.companies.remove.mockResolvedValue({ backup: 'Faktura/Sicherungen/x.zip' })
	const { wrapper, action } = await open()
	expect(wrapper.text()).toContain('Faktura/Sicherungen')
	expect(wrapper.text()).not.toContain('kept by law')
	expect(action().disabled).toBe(true)
	await wrapper.find('.dialog input').setValue('Test')
	expect(action().disabled).toBe(true)
	await wrapper.find('.dialog input').setValue('Test & Co')
	expect(action().disabled).toBe(false)
	action().callback()
	await flushPromises()
	expect(api.companies.remove).toHaveBeenCalledWith(5, 'Test & Co')
	expect(wrapper.emitted('deleted')).toHaveLength(1)
})

it('names the records that must be kept, and stays open when nothing was deleted', async () => {
	api.companies.remove.mockRejectedValue(new ApiError('The backup failed', 409, 'backup_failed', {}, [], { message: 'The backup failed' }))
	const { wrapper, action } = await open({ invoices: 2, expenses: 1 })
	expect(wrapper.text()).toContain('as a rule for 7 years: 2 invoices, 1 booked expense')
	await wrapper.find('.dialog input').setValue('Test & Co')
	action().callback()
	await flushPromises()
	expect(wrapper.text()).toContain('The backup failed')
	expect(wrapper.emitted('deleted')).toBeUndefined()
	expect(action().disabled).toBe(false)
})
