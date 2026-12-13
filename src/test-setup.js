// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// jsdom lacks ResizeObserver, which several @nextcloud/vue components use
globalThis.ResizeObserver ??= class {
	observe() {}
	unobserve() {}
	disconnect() {}
}

// Registered globally in main.js; component tests mount without main.js
import { config } from '@vue/test-utils'
import { vStackTable } from './stackTable.js'
config.global.directives = { ...config.global.directives, 'stack-table': vStackTable }
