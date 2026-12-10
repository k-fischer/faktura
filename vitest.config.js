// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

export default defineConfig({
	plugins: [vue()],
	// Normally injected by @nextcloud/vite-config at build time
	define: {
		appName: JSON.stringify('faktura'),
		appVersion: JSON.stringify('0.0.0-test'),
	},
	test: {
		environment: 'jsdom',
		include: ['src/**/*.spec.js'],
		setupFiles: ['src/test-setup.js'],
		server: {
			deps: { inline: [/@nextcloud\//] },
		},
	},
})
