// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createAppConfig } from '@nextcloud/vite-config'

// Builds src/main.js to js/faktura-main.mjs, which PageController loads.
export default createAppConfig({
	main: 'src/main.js',
}, {
	inlineCSS: { relativeCSSInjection: true },
})
