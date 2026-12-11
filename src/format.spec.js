// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { addDays, formatDate, formatDecimal, inputDecimal, periodPreset } from './format.js'

describe('formatDecimal', () => {
	it('groups and pads in German', () => {
		expect(formatDecimal('1234567.5', 2, 'de-DE')).toBe('1.234.567,50')
		expect(formatDecimal('95', 2, 'de-AT')).toBe('95,00')
	})

	it('keeps precision beyond floats', () => {
		expect(formatDecimal('12345678901234.123456', 2, 'en-US')).toBe('12,345,678,901,234.123456')
	})

	it('handles negatives, empty and garbage', () => {
		expect(formatDecimal('-0.5', 2, 'en-US')).toBe('-0.50')
		expect(formatDecimal('', 2, 'en-US')).toBe('')
		expect(formatDecimal('abc', 2, 'en-US')).toBe('abc')
		expect(formatDecimal('7.25', 0, 'en-US')).toBe('7.25')
	})
})

describe('dates', () => {
	it('adds days across month and year ends', () => {
		expect(addDays('2026-12-11', 14)).toBe('2026-12-25')
		expect(addDays('2026-12-25', 14)).toBe('2027-01-08')
	})

	it('formats in the given locale', () => {
		expect(formatDate('2026-12-25', 'de-AT')).toBe('25.12.2026')
		expect(formatDate('', 'de-AT')).toBe('')
	})

	it('gives the period presets', () => {
		expect(periodPreset('lastMonth', '2026-01-15')).toEqual(['2025-12-01', '2025-12-31'])
		expect(periodPreset('thisMonth', '2026-02-10')).toEqual(['2026-02-01', '2026-02-28'])
		expect(periodPreset('today', '2026-02-10')).toEqual(['2026-02-10', '2026-02-10'])
	})
})

describe('inputDecimal', () => {
	it('uses the locale separator without grouping', () => {
		expect(inputDecimal('1234.5', 'de-AT')).toBe('1234,5')
		expect(inputDecimal('1234.5', 'en-US')).toBe('1234.5')
		expect(inputDecimal(null, 'de-AT')).toBe('')
	})
})
