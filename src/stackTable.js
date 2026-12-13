// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * v-stack-table: on narrow screens (see mobile.css) a table is shown as a
 * list of cards, one per row, with the column heading in front of each value.
 * The directive copies the heading texts to data-label on every cell so the
 * CSS can show them; it runs again whenever the component re-renders.
 *
 * A heading that is only visually hidden (e.g. "Actions") gives no label.
 * A cell that holds nothing but an action menu is marked so it can sit in
 * the top right corner of the card.
 */

/**
 * @param {HTMLTableElement} table the table
 * @return {string[]} heading text per column (colspan expanded)
 */
function headings(table) {
	const row = table.tHead?.rows[table.tHead.rows.length - 1]
	const labels = []
	for (const th of row?.cells ?? []) {
		const text = th.querySelector('.hidden-visually') ? '' : th.textContent.trim()
		for (let i = 0; i < (th.colSpan || 1); i++) {
			labels.push(i === 0 ? text : '')
		}
	}
	return labels
}

/**
 * @param {HTMLTableElement} table the table to label
 */
export function labelCells(table) {
	const labels = headings(table)
	for (const body of [...table.tBodies, table.tFoot].filter(Boolean)) {
		for (const tr of body.rows) {
			let col = 0
			for (const td of tr.cells) {
				// A cell spanning several columns (sums, notes) has no single heading
				const label = (td.colSpan || 1) === 1 ? labels[col] : ''
				if (label) {
					td.dataset.label = label
				} else {
					delete td.dataset.label
				}
				const onlyMenu = !label && td.children.length === 1
					&& td.firstElementChild.classList.contains('action-item')
					&& td.textContent.trim() === ''
				td.classList.toggle('fk-stack__menu', onlyMenu)
				col += td.colSpan || 1
			}
		}
	}
}

export const vStackTable = {
	mounted(el) {
		el.classList.add('fk-stack')
		labelCells(el)
	},
	updated(el) {
		labelCells(el)
	},
}
