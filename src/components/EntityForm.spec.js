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

describe('EntityForm tabs', () => {
	const tabbed = [
		{ key: 'a', type: 'section', label: 'Address' },
		{ key: 'name', label: 'Name' },
		{ key: 'b', type: 'section', label: 'Tax' },
		{ key: 'vatId', label: 'VAT ID', helper: 'e.g. ATU12345678' },
	]

	it('shows one section at a time', async () => {
		const wrapper = mount(EntityForm, { props: { fields: tabbed, modelValue: {}, tabbed: true } })
		expect(wrapper.findAll('[role="tab"]').map((b) => b.text())).toEqual(['Address', 'Tax'])
		expect(wrapper.text()).toContain('Name')
		expect(wrapper.text()).not.toContain('VAT ID')
		await wrapper.findAll('[role="tab"]')[1].trigger('click')
		expect(wrapper.text()).toContain('VAT ID')
	})

	it('jumps to the tab with an error', async () => {
		const wrapper = mount(EntityForm, { props: { fields: tabbed, modelValue: {}, tabbed: true } })
		await wrapper.setProps({ errors: { vatId: 'Invalid VAT ID' } })
		expect(wrapper.text()).toContain('Invalid VAT ID')
		expect(wrapper.findAll('[role="tab"]')[1].attributes('aria-selected')).toBe('true')
	})

	it('shows a helper text only while its field has the focus', async () => {
		const wrapper = mount(EntityForm, { props: { fields: tabbed, modelValue: {} } })
		expect(wrapper.text()).not.toContain('e.g. ATU12345678')
		const field = wrapper.find('[data-key="vatId"]')
		await (field.element.tagName === 'INPUT' ? field : field.find('input')).trigger('focusin')
		expect(wrapper.text()).toContain('e.g. ATU12345678')
	})
})
