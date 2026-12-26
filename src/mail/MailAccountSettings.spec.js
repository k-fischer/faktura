// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { register } from '@nextcloud/l10n'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeAll, expect, it, vi } from 'vitest'
import MailAccountSettings from './MailAccountSettings.vue'
import german from '../../l10n/de.json'
import { api } from '../api.js'

const MESSAGE = 'The server "mail.example.org" is in a local network; the Nextcloud admin has to allow local servers first.'
const GERMAN = 'Der Server „mail.example.org“ steht in einem lokalen Netzwerk. Der Nextcloud-Administrator muss lokale Server zuerst erlauben.'

beforeAll(() => register('faktura', german.translations))

it.each([
	['a failed test', { ok: false, kind: 'connect', message: MESSAGE, folders: [] }, GERMAN],
	['a failed copy', { ok: true, sentTo: 'a@example.org', folders: [], sentFolderError: MESSAGE }, GERMAN],
	['a text of the mail server', { ok: false, kind: 'login', message: '535: "a" 5; b', folders: [] }, '535: "a" 5; b'],
])('shows the reason of %s', async (name, result, text) => {
	vi.spyOn(api.mailAccount, 'get').mockResolvedValue({ enabled: true, saveSent: true, sentFolder: 'Sent', hasPassword: true })
	vi.spyOn(api.inbox, 'list').mockResolvedValue([])
	vi.spyOn(api.mailAccount, 'test').mockResolvedValue(result)
	const view = mount(MailAccountSettings, { props: { companyId: 1 } })
	await flushPromises()
	await view.findAll('.mail-account__actions button')[0].trigger('click')
	await flushPromises()
	expect(view.find('.mail-account__detail').text()).toContain(text)
})
