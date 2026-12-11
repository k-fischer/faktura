// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { ApiError, errorText, hasFieldErrors } from './api.js'
import { mailBlocked } from './mail.js'

describe('errorText', () => {
	it('shows the server message', () => {
		const e = new ApiError('Only finalized invoices and credit notes can be sent.', 409, 'not_final', {}, [], { message: 'Only finalized invoices and credit notes can be sent.' })
		expect(errorText(e)).toBe('Only finalized invoices and credit notes can be sent.')
	})

	it('is never empty, also without a message from the server', () => {
		expect(errorText(new ApiError('Request failed with status code 502', 502, 'network', {}, [], {})))
			.toBe('The server could not process the request (error 502). Please try again later.')
		expect(errorText(new ApiError('Network Error', 0, 'network'))).toContain('cannot be reached')
		expect(errorText(new Error(''))).not.toBe('')
	})

	it('treats an empty field list as no field errors', () => {
		// ApiError always has fields = {}; a truthy check made mail errors silent
		expect(hasFieldErrors(new ApiError('x', 409, 'mail'))).toBe(false)
		expect(hasFieldErrors(new ApiError('x', 422, 'validation', { to: 'Required' }))).toBe(true)
	})
})

describe('mailBlocked', () => {
	it('blocks sending only when no mail server can work', () => {
		expect(mailBlocked({ state: 'missing' })).toBe(true)
		expect(mailBlocked({ state: 'disabled' })).toBe(true)
		expect(mailBlocked({ state: 'unverified' })).toBe(false)
		expect(mailBlocked({ state: 'ok' })).toBe(false)
		expect(mailBlocked(null)).toBe(false)
	})
})
