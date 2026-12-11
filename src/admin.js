// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Admin settings page (templates/admin.php): saves the MCP settings on every change.
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

function init() {
	const root = document.getElementById('faktura-admin-mcp')
	if (!root) {
		return
	}
	const status = document.getElementById('faktura-mcp-status')
	const enabled = document.getElementById('faktura-mcp-enabled')
	const groups = [...root.querySelectorAll('.faktura-mcp-group')]
	const details = document.getElementById('faktura-mcp-details')

	// The tool groups only matter while the server is on: grey them out otherwise
	const showState = () => {
		const on = enabled.checked
		details.disabled = !on
		document.getElementById('faktura-mcp-switch').classList.toggle('is-on', on)
		document.getElementById('faktura-mcp-state-on').hidden = !on
		document.getElementById('faktura-mcp-state-off').hidden = on
	}

	const save = async () => {
		status.textContent = t('faktura', 'Saving …')
		status.className = 'msg'
		try {
			await axios.put(generateUrl('/apps/faktura/api/admin/mcp'), {
				enabled: enabled.checked,
				groups: groups.filter((g) => g.checked).map((g) => g.value),
			})
			status.textContent = t('faktura', 'Saved')
			status.className = 'msg success'
		} catch {
			status.textContent = t('faktura', 'Could not save the settings')
			status.className = 'msg error'
		}
	}
	enabled.addEventListener('change', () => {
		showState()
		save()
	})
	groups.forEach((g) => g.addEventListener('change', save))
	document.getElementById('faktura-mcp-endpoint')?.addEventListener('focus', (e) => e.target.select())
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init)
} else {
	init()
}
