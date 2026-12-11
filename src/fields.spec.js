// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { articlePreview, customerPreview } from './fields.js'

const options = {
	units: { C62: 'pcs', HUR: 'h' },
	vatRates: [{ key: 'standard', rate: '20.00', label: 'Standard rate 20 %' }, { key: 'zero', rate: '0.00', label: 'Exempt' }],
}

describe('dialog previews', () => {
	it('summarizes a customer', () => {
		expect(customerPreview({ name: 'Musterbau GmbH', kind: 'business', customerNumber: 'K-1', postalCode: '4020', city: 'Linz', countryCode: 'AT' }))
			.toEqual({ title: 'Musterbau GmbH', subtitle: 'K-1 · Business · 4020 Linz, AT' })
		expect(customerPreview({}).title).toBe('')
	})

	it('shows net and gross price of an article', () => {
		const p = articlePreview({ name: 'Support', unitPrice: '95,5', unitCode: 'HUR', vatRateKey: 'standard' }, options, 'EUR')
		expect(p.title).toBe('Support')
		expect(p.subtitle).toMatch(/95[.,]50.*net per h · .*114[.,]60.*gross · Standard rate 20 %/)
	})

	it('leaves out the price while it is empty, and the gross price without VAT', () => {
		expect(articlePreview({ unitPrice: '', vatRateKey: 'standard' }, options, 'EUR').subtitle).toBe('Standard rate 20 %')
		expect(articlePreview({ unitPrice: '10', unitCode: 'C62', vatRateKey: 'zero' }, options, 'EUR').subtitle).not.toContain('gross')
	})
})
