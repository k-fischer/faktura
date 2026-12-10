// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { formatDecimal } from './format.js'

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
