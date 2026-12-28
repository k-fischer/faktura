// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import axios from '@nextcloud/axios'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SendMailDialog from './SendMailDialog.vue'

const pickNodes = vi.fn()
vi.mock('@nextcloud/dialogs', () => {
	const builder = { setMultiSelect: () => builder, addButton: () => builder, build: () => ({ pickNodes }) }
	return { getFilePickerBuilder: () => builder }
})
vi.mock('@nextcloud/axios', () => ({ default: { request: vi.fn() } }))

const suggestion = { to: 'a@b.example', cc: '', subject: 'Rechnung', body: 'Hallo', attachments: ['RE-1.pdf'], replyTo: 'x@y.example', mailServer: null }
const AppDialog = { props: ['buttons'], template: '<div><slot /></div>' }

describe('SendMailDialog', () => {
	const open = async () => {
		const wrapper = shallowMount(SendMailDialog, { props: { companyId: 1, documentId: 7 }, global: { stubs: { AppDialog } } })
		await flushPromises()
		return wrapper
	}
	const click = (wrapper, index) => wrapper.findAll('.send-mail__add nc-button-stub')[index].trigger('click')
	const sendButton = (wrapper) => wrapper.findComponent(AppDialog).props('buttons')[1]
	const upload = async (wrapper, ...files) => {
		const input = wrapper.find('input[type=file]')
		Object.defineProperty(input.element, 'files', { value: files, configurable: true })
		await input.trigger('change')
	}

	beforeEach(() => {
		axios.request.mockReset()
		axios.request.mockResolvedValue({ data: suggestion })
		pickNodes.mockReset()
	})

	it('names files from Nextcloud by their path, each once', async () => {
		pickNodes.mockResolvedValue([
			{ type: 'file', basename: 'Stunden.pdf', size: 10, path: '/Stunden.pdf' },
			{ type: 'folder', basename: 'Ordner', size: 10, path: '/Ordner' },
		])
		const wrapper = await open()
		await click(wrapper, 0)
		await flushPromises()
		await click(wrapper, 0)
		await flushPromises()
		sendButton(wrapper).callback()
		await flushPromises()
		expect(axios.request.mock.lastCall[0].data).toMatchObject({ to: 'a@b.example', paths: ['/Stunden.pdf'] })
		expect(wrapper.emitted('sent')).toHaveLength(1)
	})

	it('uploads files from the computer as a form', async () => {
		const wrapper = await open()
		await upload(wrapper, new File(['abc'], 'Plan.txt'))
		sendButton(wrapper).callback()
		await flushPromises()
		const { data } = axios.request.mock.lastCall[0]
		expect(data).toBeInstanceOf(FormData)
		expect(data.get('subject')).toBe('Rechnung')
		expect(data.get('copyToCompany')).toBe('false')
		expect(data.getAll('files[]').map((f) => f.name)).toEqual(['Plan.txt'])
	})

	it('refuses too many files until one is removed', async () => {
		const wrapper = await open()
		await upload(wrapper, ...Array.from({ length: 11 }, (_, i) => new File(['x'], `${i}.txt`)))
		expect(sendButton(wrapper).disabled).toBe(true)
		await wrapper.find('li nc-button-stub').trigger('click')
		expect(sendButton(wrapper).disabled).toBe(false)
	})
})
