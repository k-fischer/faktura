// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, test as setup } from '@playwright/test'

// Logs in once; the other tests reuse the session
setup('log in', async ({ page }) => {
	await page.goto('/index.php/login')
	await page.locator('#user').fill('admin')
	await page.locator('#password').fill('admin')
	await page.locator('button[type=submit]').first().click()
	await expect(page).not.toHaveURL(/login/)
	await page.context().storageState({ path: 'tests/e2e/.auth/admin.json' })
})
