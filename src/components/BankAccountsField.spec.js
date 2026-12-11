// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import BankAccountsField from './BankAccountsField.vue'

describe('BankAccountsField', () => {
	it('adds a row with the customer as holder', async () => {
		const wrapper = mount(BankAccountsField, { props: { modelValue: [], holder: 'Beispiel GmbH' } })
		await wrapper.findAll('button').at(-1).trigger('click')
		expect(wrapper.emitted('update:modelValue')[0][0]).toEqual([{ holder: 'Beispiel GmbH', iban: '', bic: '' }])
	})

	it('shows the IBAN in groups, stores it compact and shows row errors', async () => {
		const wrapper = mount(BankAccountsField, {
			props: { modelValue: [{ holder: 'A', iban: 'AT022050302101023600', bic: null }], errors: { 'bankAccounts.0.iban': 'Invalid IBAN' } },
		})
		const iban = wrapper.findAll('input')[1]
		expect(iban.element.value).toBe('AT02 2050 3021 0102 3600')
		expect(wrapper.text()).toContain('Invalid IBAN')
		await iban.setValue('de89 3704 0044 0532 0130 00')
		expect(wrapper.emitted('update:modelValue').at(-1)[0][0].iban).toBe('DE89370400440532013000')
	})
})
