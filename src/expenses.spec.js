// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { amountErrors, applyScan, canSplit, e6ToDecimal, emptyExpenseLine, filterExpenses, importSummary, isForeignRate, keptTax, lineParts, mayOweDomesticVat, mayOweVat, noInputTaxLaw, scanText, setCategory, setVatCase, splitLine, splitPositions, statedTax, usualVatRate, vatCaseOptions, vatCaseText } from './expenses.js'
import { inputDecimal } from './format.js'

describe('expenses', () => {
	it('filters the list by status, missing receipt and text', () => {
		const rows = [
			{ id: 1, status: 'draft', supplierName: 'Büro AG', fileId: null, grossTotal: 12000 },
			{ id: 2, status: 'booked', supplierName: 'Tankstelle', number: 'AB-2026-0002', fileId: 5, grossTotal: 6050 },
			{ id: 3, status: 'booked', supplierName: 'Tankstelle', reversesId: 2, fileId: null, grossTotal: -6050 },
		]
		const ids = (filter, search = '') => filterExpenses(rows, filter, search).map((r) => r.id)
		expect(ids('all')).toEqual([1, 2, 3])
		expect(ids('draft')).toEqual([1])
		// The reversal has the receipt of its original
		expect(ids('missing')).toEqual([1])
		expect(ids('all', ' büro ')).toEqual([1])
		expect(ids('booked', '60.50')).toEqual([2, 3])
		expect(ids('all', 'ab-2026-0002')).toEqual([2])
	})

	it('formats scaled rates', () => {
		expect(e6ToDecimal(20000000)).toBe('20')
		expect(e6ToDecimal(7500000)).toBe('7.5')
		expect(e6ToDecimal(-1500000)).toBe('-1.5')
	})

	it('splits gross and net amounts like the server', () => {
		expect(splitLine(120000000n, 20000000n, true)).toEqual({ net: 10000n, tax: 2000n, gross: 12000n })
		expect(splitLine(100000000n, 10000000n, false)).toEqual({ net: 10000n, tax: 1000n, gross: 11000n })
		// 10.00 gross at 19 % -> 8.40 net
		expect(splitLine(10000000n, 19000000n, true)).toEqual({ net: 840n, tax: 160n, gross: 1000n })
		expect(splitLine(null, 0n, true)).toBeNull()
	})
})

describe('VAT rate of the country', () => {
	const options = { vatRates: [{ key: 'standard', rate: '19' }, { key: 'reduced_7', rate: '7' }], knownVatRates: ['19', '7', '16', '5'] }

	it('is the default of a new line', () => {
		expect(emptyExpenseLine(usualVatRate(options)).vatRate).toBe('19')
		expect(usualVatRate({ vatRates: [] })).toBe('')
	})

	it('points out other rates', () => {
		expect(['19', '7,0', '16', '0', ''].some((r) => isForeignRate(r, options))).toBe(false)
		expect(isForeignRate('20', options)).toBe(true)
		expect(isForeignRate('1,9', options)).toBe(true)
		expect(isForeignRate('20', {})).toBe(false)
	})
})

describe('applyScan', () => {
	const invoice = {
		format: 'ubl',
		supplierName: 'Bürobedarf Nord GmbH',
		supplierVatId: 'DE123456789',
		supplierCountry: 'DE',
		invoiceNumber: '2026-4711',
		issueDate: '2026-11-28',
		paymentMethod: 'transfer',
		currency: 'EUR',
		lines: [{ amount: '100.00', vatRate: '19', category: 'other', description: 'Toner' }],
		warnings: [],
	}

	it('fills an empty form', () => {
		const form = { supplierName: '', supplierVatId: '', supplierCountry: '', receiptNumber: '', receiptDate: '', paymentMethod: 'cash', amountsAreGross: true, lines: [emptyExpenseLine()] }
		expect(applyScan(form, invoice)).toBe(true)
		expect(form.supplierName).toBe('Bürobedarf Nord GmbH')
		expect(form.receiptDate).toBe('2026-11-28')
		expect(form.amountsAreGross).toBe(false)
		expect(form.paymentMethod).toBe('transfer')
		expect(form.lines).toEqual([{ ...emptyExpenseLine(), amount: inputDecimal('100.00'), vatRate: '19', description: 'Toner' }])
	})

	it('keeps what the user entered', () => {
		const line = { ...emptyExpenseLine(), amount: '50' }
		const form = { supplierName: 'Mine', supplierVatId: '', supplierCountry: '', receiptNumber: '', receiptDate: '', paymentMethod: 'cash', amountsAreGross: true, lines: [line] }
		expect(applyScan(form, invoice)).toBe(false)
		expect(form.supplierName).toBe('Mine')
		expect(form.receiptNumber).toBe('2026-4711')
		expect(form.lines).toEqual([line])
		expect(form.amountsAreGross).toBe(true)
		expect(form.paymentMethod).toBe('cash')
	})

	it('takes gross lines from a text scan', () => {
		const form = { supplierName: '', supplierVatId: '', supplierCountry: '', receiptNumber: '', receiptDate: '', paymentMethod: 'cash', amountsAreGross: false, lines: [emptyExpenseLine()] }
		const scan = { ...invoice, format: 'pdf_text', amountsAreGross: true, paymentMethod: null, warnings: ['guessed'] }
		expect(applyScan(form, scan)).toBe(true)
		expect(form.amountsAreGross).toBe(true)
		expect(form.paymentMethod).toBe('cash')
		expect(scanText(scan, true)).toContain('guesses')
	})

	it('describes warnings', () => {
		const text = scanText({ ...invoice, warnings: ['reverse_charge', 'unknown'] }, true)
		expect(text).toContain('XRechnung (UBL)')
		expect(text).toContain('reverse charge')
	})

	it('takes over that the customer owes the VAT, but not for other lines', () => {
		const form = { lines: [emptyExpenseLine()], vatCase: null }
		applyScan(form, { vatCase: 'service_eu', lines: [{ amount: '50.00', vatRate: '20', category: 'telecom' }] })
		expect(form.vatCase).toBe('service_eu')
		const typed = { lines: [{ ...emptyExpenseLine(), amount: '12' }], vatCase: null }
		applyScan(typed, { vatCase: 'service_eu', lines: [{ amount: '50.00', vatRate: '20', category: 'telecom' }] })
		expect(typed.vatCase).toBe(null)
	})
})

describe('positions of an e-invoice', () => {
	const item = (line, description, amount, tax, kind = 'item') => ({ line, kind, description, amount, vatRate: '19', tax })
	const positions = { totals: ['0.21'], items: [item(0, 'A', '0.07', '0.02'), item(0, 'B', '0.07', '0.01'), item(0, 'C', '0.07', '0.01')], problem: null }
	const form = (line = {}, more = {}) => ({ amountsAreGross: false, vatCase: null, lines: [{ ...emptyExpenseLine('19'), amount: '0,21', description: 'A, B, C', ...line }], ...more })
	const sum = (f) => f.lines.reduce((s, l) => s + Number(lineParts(l, f).tax), 0)

	it('become lines with the choices of the line they came from and the VAT of the invoice', () => {
		const f = form({ category: 'telecom', privatePercent: '50', deductible: false })
		expect(canSplit(f, positions)).toBe(true)
		splitPositions(f, positions)
		expect(f.lines).toHaveLength(3)
		expect(f.lines[1]).toMatchObject({ category: 'telecom', privatePercent: '50', deductible: false, description: 'B', amount: inputDecimal('0.07'), vatRate: '19' })
		expect(sum(f)).toBe(4)
		expect(canSplit(f, positions)).toBe(false)
	})

	it('can be split from a stored draft, which has gross amounts', () => {
		const f = form({ amount: '0,25' }, { amountsAreGross: true })
		expect(canSplit(f, positions)).toBe(true)
		splitPositions(f, positions)
		expect(f.amountsAreGross).toBe(false)
	})

	it('are not offered once the lines are not those of the invoice any more', () => {
		expect(canSplit(form({ amount: '0,20' }), positions)).toBe(false)
		expect(canSplit(form({ amount: '' }), positions)).toBe(false)
		expect(canSplit({ ...form(), lines: [...form().lines, { ...emptyExpenseLine(), amount: '1' }] }, positions)).toBe(false)
		expect(canSplit(form(), null)).toBe(false)
		expect(canSplit(form(), { ...positions, items: [], problem: 'mismatch' })).toBe(false)
	})

	it('are offered for one position per rate as well, for the descriptions', () => {
		const two = { totals: ['10.00', '20.00'], items: [item(0, 'A', '10.00', '1.90'), item(1, 'B', '20.00', '3.80')], problem: null }
		const f = form({ amount: '10' })
		f.lines.push({ ...f.lines[0], amount: '20', category: 'goods' })
		expect(canSplit(f, two)).toBe(true)
		splitPositions(f, two)
		expect(f.lines.map((l) => [l.category, l.description])).toEqual([['other', 'A'], ['goods', 'B']])
		expect(canSplit(f, two)).toBe(false)
	})

	it('name a discount without a text', () => {
		const f = form({ amount: '90' })
		splitPositions(f, { totals: ['90.00'], items: [item(0, 'A', '100.00', '19.00'), item(0, '', '-10.00', '-1.90', 'allowance')], problem: null })
		expect(f.lines[1]).toMatchObject({ description: 'Discount', amount: inputDecimal('-10.00') })
	})

	it('have the rate of the own country where the company owes the VAT', () => {
		const f = form({ amount: '0,21', vatRate: '20' }, { vatCase: 'service_eu' })
		splitPositions(f, { ...positions, items: positions.items.map((i) => ({ ...i, vatRate: '0', tax: '0.00' })) })
		expect(f.lines.map((l) => l.vatRate)).toEqual(['20', '20', '20'])
		expect(f.lines.every((l) => keptTax(l, f) === null)).toBe(true)
	})

	it('lose the VAT of the invoice when amount, rate or kind of amount change', () => {
		const f = form()
		splitPositions(f, positions)
		const [line] = f.lines
		expect(keptTax(line, f)).toBe(2n)
		expect(keptTax({ ...line, amount: '0.07' }, f)).toBe(2n)
		expect(keptTax({ ...line, category: 'office' }, f)).toBe(2n)
		expect(keptTax({ ...line, amount: '0,08' }, f)).toBe(null)
		expect(keptTax({ ...line, vatRate: '20' }, f)).toBe(null)
		expect(keptTax(line, { ...f, amountsAreGross: true })).toBe(null)
		expect(keptTax(line, { ...f, vatCase: 'service_eu' })).toBe(null)
	})

	it('keep it from a stored line, which has gross amounts', () => {
		const line = { amount: '0,09', vatRate: '19' }
		line.stated = statedTax(line, 2, true)
		expect(lineParts(line, { amountsAreGross: true, vatCase: null })).toEqual({ net: 7n, tax: 2n, gross: 9n })
		// Nothing to keep where the rate gives the same
		expect(statedTax({ amount: '119', vatRate: '19' }, 1900, true)).toBe(null)
	})
})

describe('VAT owed by the company', () => {
	const options = { vatRates: [{ key: 'standard', rate: '20' }], knownVatRates: ['20', '10'] }

	it('needs the rate of its own country', () => {
		const form = { vatCase: null, lines: [{ vatRate: '0' }, { vatRate: '23' }, { vatRate: '10' }] }
		setVatCase(form, 'goods_eu', options)
		expect(form).toEqual({ vatCase: 'goods_eu', lines: [{ vatRate: '20' }, { vatRate: '20' }, { vatRate: '10' }] })
		form.lines[0].vatRate = '0'
		setVatCase(form, 'service_eu', options)
		expect(form.lines[0].vatRate).toBe('0')
		setVatCase(form, 'none', options)
		expect(form.vatCase).toBe(null)
	})

	it.each([
		['IE 6388047V', '', true],
		['EU372000041', '', true],
		['', 'US', true],
		['ATU12345678', 'AT', false],
		['', '', false],
	])('is asked for without VAT from abroad: %s %s', (supplierVatId, supplierCountry, expected) => {
		const form = { supplierVatId, supplierCountry, vatCase: null, lines: [{ amount: '100', vatRate: '0' }] }
		expect(mayOweVat(form, 'AT')).toBe(expected)
		expect(mayOweVat({ ...form, vatCase: 'service_eu' }, 'AT')).toBe(false)
		expect(mayOweVat({ ...form, lines: [{ amount: '100', vatRate: '20' }, { amount: '', vatRate: '0' }] }, 'AT')).toBe(false)
	})

	it('offers the domestic cases of the country', () => {
		const values = (country) => vatCaseOptions(country).slice(4).map((o) => o.value)
		expect(values('AT')).toEqual(['construction', 'scrap', 'devices', 'collateral'])
		expect(values('DE')).toEqual(['construction', 'cleaning', 'scrap', 'metals', 'devices', 'collateral'])
		expect(values('')).toEqual([])
	})

	it('says when a domestic case applies', () => {
		expect(vatCaseText('construction', false, 'AT')).toContain('hired for the construction work')
		expect(vatCaseText('construction', false, 'DE')).toContain('regularly does construction work')
		expect(vatCaseText('metals', false, 'DE')).toContain('5.000 €')
		expect(vatCaseText('scrap', false, 'DE')).not.toContain('5.000 €')
	})

	it('is asked for when a subcontractor in the country charges none', () => {
		const form = { supplierVatId: 'ATU12345678', supplierCountry: 'AT', vatCase: null, lines: [{ category: 'subcontractors', amount: '100', vatRate: '0' }] }
		expect(mayOweDomesticVat(form, 'AT')).toBe(true)
		expect(mayOweDomesticVat({ ...form, supplierCountry: 'IE' }, 'AT')).toBe(false)
		expect(mayOweDomesticVat({ ...form, vatCase: 'construction' }, 'AT')).toBe(false)
		expect(mayOweDomesticVat({ ...form, lines: [{ category: 'office', amount: '100', vatRate: '0' }] }, 'AT')).toBe(false)
	})

	it('explains what it means for small businesses', () => {
		expect(vatCaseText(null, true, 'AT')).toBe('')
		expect(vatCaseText('service_eu', false, 'AT')).toContain('can usually deduct')
		expect(vatCaseText('service_eu', true, 'AT')).not.toContain('€')
		expect(vatCaseText('goods_eu', true, 'AT')).toContain('11.000 €')
		expect(vatCaseText('goods_eu', true, 'DE')).toContain('12.500 €')
	})
})

describe('input tax of cars in Austria', () => {
	const categories = [{ key: 'vehicle', noInputTaxLaw: '§ 12' }, { key: 'office', noInputTaxLaw: null }, { key: 'other', noInputTaxLaw: null }]

	it('is preselected as usual for the category, and stays as chosen otherwise', () => {
		const line = emptyExpenseLine('20')
		setCategory(line, 'vehicle', categories)
		expect(line).toMatchObject({ category: 'vehicle', deductible: false })
		setCategory(line, 'office', categories)
		expect(line.deductible).toBe(true)
		line.deductible = false
		setCategory(line, 'other', categories)
		expect(line.deductible).toBe(false)
	})

	it('names the law for the category and for costs of a vehicle', () => {
		expect(noInputTaxLaw(categories, { category: 'vehicle' })).toBe('§ 12')
		expect(noInputTaxLaw(categories, { category: 'other', vehicle: 'W-1' })).toBe('§ 12')
		expect(noInputTaxLaw(categories, { category: 'other' })).toBe('')
		expect(noInputTaxLaw([], { category: 'vehicle' })).toBe('')
	})

	it('is not taken over from a scanned fuel receipt', () => {
		const form = { lines: [emptyExpenseLine()] }
		applyScan(form, { lines: [{ amount: '50.00', vatRate: '20', category: 'vehicle' }] }, '20', categories)
		expect(form.lines[0].deductible).toBe(false)
	})
})

describe('amountErrors', () => {
	it('names amounts that cannot be read', () => {
		expect(amountErrors([{ amount: '12' }, { amount: 'abc' }, { amount: '' }])).toEqual({ 'lines.1.amount': 'Invalid number' })
		expect(amountErrors([{ amount: '' }], true)).toEqual({ 'lines.0.amount': 'Required' })
	})
})

describe('importSummary', () => {
	it('counts drafts and lists skipped files', () => {
		const s = importSummary({ created: [{ format: 'ubl' }, { format: null }], skipped: [{ name: 'a.pdf', reason: 'already_imported' }] })
		expect(s.type).toBe('warning')
		expect(s.text).toContain('2 drafts created')
		expect(s.text).toContain('a.pdf (already imported)')
		expect(importSummary({ created: [], skipped: [] }).type).toBe('success')
	})
})
