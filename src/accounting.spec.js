// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { accountGroups, exportWarning } from './accounting.js'

describe('accountGroups', () => {
	it('groups the account keys of a chart', () => {
		const groups = accountGroups(
			{ debtors: '10000', bank: '1200', revenue_19: '8400', revenue_ic_supply: '8125', expense_office: '4930', bu_input_19: '9' },
			[{ key: 'office', label: 'Office' }],
		)
		expect(groups.map((g) => g.items.map((i) => i.key))).toEqual([
			['debtors', 'bank'],
			['revenue_19', 'revenue_ic_supply'],
			['expense_office'],
			['bu_input_19'],
		])
		expect(groups[1].items[0].label).toBe('Revenue 19 %')
		expect(groups[2].items[0].label).toBe('Office')
	})

	it('leaves out empty groups', () => {
		expect(accountGroups({ debtors: '20000' }, []).length).toBe(1)
	})

	it('describes warnings', () => {
		expect(exportWarning({ code: 'no_revenue_account', document: 'RE-1 (S 16 %)' })).toContain('RE-1')
	})
})

describe('debtor account warnings', () => {
	it('explains assignment and length', () => {
		expect(exportWarning({ code: 'debtors_to_assign', document: '2' })).toContain('2')
		expect(exportWarning({ code: 'debtor_length', document: '1234' })).toContain('1234')
		expect(exportWarning({ code: 'creditors_to_assign', document: '3' })).toContain('3')
		expect(exportWarning({ code: 'creditor_length', document: '7001' })).toContain('7001')
	})
})
