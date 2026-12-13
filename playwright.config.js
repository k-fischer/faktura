// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Browser tests of the main flows; run with build-tools/ci-e2e.sh, which
// starts a fresh Nextcloud (German UI) and sets E2E_BASE_URL.
import { defineConfig, devices } from '@playwright/test'

export default defineConfig({
	testDir: 'tests/e2e',
	// The flows build on each other (company, customer, invoice, ...)
	workers: 1,
	fullyParallel: false,
	retries: process.env.CI ? 1 : 0,
	timeout: 60_000,
	expect: { timeout: 15_000 },
	reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
	use: {
		baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:8099',
		locale: 'de-AT',
		timezoneId: 'Europe/Vienna',
		viewport: { width: 1400, height: 900 },
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [
		{ name: 'setup', testMatch: /auth\.setup\.js/ },
		{
			name: 'chromium',
			testIgnore: /mobile\.spec\.js/,
			use: { ...devices['Desktop Chrome'], viewport: { width: 1400, height: 900 }, storageState: 'tests/e2e/.auth/admin.json' },
			dependencies: ['setup'],
		},
		{
			// Phone-sized screen; Chromium with its desktop user agent, because
			// Nextcloud refuses the dated iOS versions of Playwright's devices.
			name: 'mobile',
			testMatch: /mobile\.spec\.js/,
			use: { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 }, hasTouch: true, storageState: 'tests/e2e/.auth/admin.json' },
			dependencies: ['chromium'],
		},
	],
})
