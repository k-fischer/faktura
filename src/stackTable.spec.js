// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { labelCells } from './stackTable.js'

/**
 * @param {string} html table markup
 * @return {HTMLTableElement}
 */
function table(html) {
	const el = document.createElement('table')
	el.innerHTML = html
	return el
}

describe('labelCells', () => {
	it('copies the column headings to the cells', () => {
		const el = table('<thead><tr><th>No.</th><th>Customer</th><th class="num">Total</th></tr></thead>'
			+ '<tbody><tr><td>1</td><td>ACME</td><td>10</td></tr></tbody>')
		labelCells(el)
		expect([...el.tBodies[0].rows[0].cells].map((td) => td.dataset.label)).toEqual(['No.', 'Customer', 'Total'])
	})

	it('gives no label for visually hidden headings and marks a lone action menu', () => {
		const el = table('<thead><tr><th>No.</th><th><span class="hidden-visually">Actions</span></th></tr></thead>'
			+ '<tbody><tr><td>1</td><td><div class="action-item"></div></td></tr></tbody>')
		labelCells(el)
		const menu = el.tBodies[0].rows[0].cells[1]
		expect(menu.dataset.label).toBeUndefined()
		expect(menu.classList.contains('fk-stack__menu')).toBe(true)
	})

	it('skips cells spanning several columns and keeps counting after them', () => {
		const el = table('<thead><tr><th>A</th><th>B</th><th>C</th></tr></thead>'
			+ '<tfoot><tr><td colspan="2">Sum</td><td>5</td></tr></tfoot>')
		labelCells(el)
		const [sum, value] = el.tFoot.rows[0].cells
		expect(sum.dataset.label).toBeUndefined()
		expect(value.dataset.label).toBe('C')
	})

	it('removes a label that no longer applies', () => {
		const el = table('<thead><tr><th>A</th></tr></thead><tbody><tr><td data-label="Old">1</td></tr></tbody>')
		el.tHead.rows[0].cells[0].textContent = ''
		labelCells(el)
		expect(el.tBodies[0].rows[0].cells[0].dataset.label).toBeUndefined()
	})
})
