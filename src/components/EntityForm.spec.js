// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import EntityForm from './EntityForm.vue'

const fields = [
	{ key: 'name', label: 'Name', required: true },
	{ key: 'section', type: 'section', label: 'Tax' },
	{ key: 'vatId', label: 'VAT ID' },
]

describe('EntityForm', () => {
	it('marks required fields and shows server errors', () => {
		const wrapper = mount(EntityForm, { props: { fields, modelValue: { name: 'A' }, errors: { vatId: 'Invalid VAT ID' } } })
		expect(wrapper.text()).toContain('Name *')
		expect(wrapper.text()).toContain('Tax')
		expect(wrapper.text()).toContain('Invalid VAT ID')
	})

	it('emits a new object on input', async () => {
		const wrapper = mount(EntityForm, { props: { fields, modelValue: { name: 'A' } } })
		await wrapper.findAll('input')[1].setValue('ATU12345678')
		expect(wrapper.emitted('update:modelValue').at(-1)[0]).toEqual({ name: 'A', vatId: 'ATU12345678' })
	})
})
