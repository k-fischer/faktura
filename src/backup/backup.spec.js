// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { backupFields, formatSize, verifySummary } from './backup.js'

describe('backup', () => {
	it('names the default folder in the help text', () => {
		const folder = backupFields('Faktura/Sicherungen').find((f) => f.key === 'folder')
		expect(folder.helper).toContain('Faktura/Sicherungen')
	})

	it('formats sizes', () => {
		expect(formatSize(null)).toBe('')
		expect(formatSize(512)).toBe('512 B')
		expect(formatSize(1536)).toBe('1,5 KB')
		expect(formatSize(5 * 1024 * 1024)).toBe('5,0 MB')
	})

	it('summarises a check', () => {
		expect(verifySummary({ ok: false })).toContain('damaged')
		expect(verifySummary({ ok: true, rows: 12, files: 3 })).toContain('12 records')
	})
})
