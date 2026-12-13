// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { showError } from '@nextcloud/dialogs'
import { createApp } from 'vue'
import App from './App.vue'
import { ApiError, errorText } from './api.js'
import { vStackTable } from './stackTable.js'

import './mobile.css'

// Last line of defence: a failed request nobody caught still tells the user
window.addEventListener('unhandledrejection', (event) => {
	if (event.reason instanceof ApiError) {
		showError(errorText(event.reason))
	}
})

createApp(App)
	.directive('stack-table', vStackTable)
	.mount('#faktura')
