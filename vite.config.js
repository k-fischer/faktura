// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createAppConfig } from '@nextcloud/vite-config'

// Builds src/main.js to js/faktura-main.mjs, which PageController loads, and
// src/admin.js to js/faktura-admin.mjs for the admin settings page.
export default createAppConfig({
	main: 'src/main.js',
	admin: 'src/admin.js',
}, {
	inlineCSS: { relativeCSSInjection: true },
})
