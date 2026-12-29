<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="t('faktura', 'Send by e-mail')"
		:input="form"
		:busy="busy"
		size="normal"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<NcLoadingIcon v-if="!form" :size="32" />
		<form v-else class="send-mail" @submit.prevent="send">
			<MailServerNote :status="form.mailServer" />
			<NcNoteCard v-if="error" v-reveal="error" type="error">
				<p>{{ error }}</p>
				<p v-if="errorCode === 'mail_not_configured' && form.mailServer?.settingsUrl">
					<a
						:href="form.mailServer.settingsUrl"
						target="_blank"
						rel="noopener"
						class="send-mail__link">
						{{ t('faktura', 'Set up the mail server') }} ↗
					</a>
				</p>
			</NcNoteCard>
			<NcTextField
				v-model="form.to"
				:label="t('faktura', 'To') + ' *'"
				:error="!!fieldErrors.to"
				:helperText="fieldErrors.to ? t('faktura', fieldErrors.to) : t('faktura', 'Several addresses separated by commas')" />
			<NcTextField
				v-model="form.cc"
				:label="t('faktura', 'Cc')"
				:error="!!fieldErrors.cc"
				:helperText="fieldErrors.cc ? t('faktura', fieldErrors.cc) : ''" />
			<NcTextField
				v-model="form.subject"
				:label="t('faktura', 'Subject') + ' *'"
				:error="!!fieldErrors.subject"
				:helperText="fieldErrors.subject ? t('faktura', fieldErrors.subject) : ''" />
			<NcTextArea
				v-model="form.body"
				:label="t('faktura', 'Message') + ' *'"
				rows="12"
				resize="vertical"
				:error="!!fieldErrors.body" />
			<NcCheckboxRadioSwitch v-if="form.replyTo" v-model="form.copyToCompany">
				{{ t('faktura', 'Send a copy to {email}', { email: form.replyTo }) }}
			</NcCheckboxRadioSwitch>
			<section class="send-mail__attachments" :aria-label="t('faktura', 'Attachments')">
				<strong>{{ t('faktura', 'Attachments') }}</strong>
				<ul>
					<li v-for="name in form.attachments" :key="name">
						<span class="send-mail__file">{{ name }}</span>
					</li>
					<li v-for="(f, i) in form.files" :key="f.key">
						<span class="send-mail__file">{{ f.name }}</span>
						<span class="send-mail__hint">{{ formatSize(f.size) }}</span>
						<NcButton
							variant="tertiary"
							:disabled="busy"
							:aria-label="t('faktura', 'Remove {name}', { name: f.name })"
							:title="t('faktura', 'Remove {name}', { name: f.name })"
							@click="removeFile(i)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiClose" />
							</template>
						</NcButton>
					</li>
				</ul>
				<NcNoteCard
					v-if="filesError"
					v-reveal="filesError"
					type="error"
					:text="filesError" />
				<div class="send-mail__add">
					<NcButton :disabled="busy" @click="pickFiles">
						<template #icon>
							<NcIconSvgWrapper :path="mdiFolderOutline" />
						</template>
						{{ t('faktura', 'Add from Files') }}
					</NcButton>
					<NcButton :disabled="busy" @click="fileInput.click()">
						<template #icon>
							<NcIconSvgWrapper :path="mdiUpload" />
						</template>
						{{ t('faktura', 'Upload from this device') }}
					</NcButton>
					<input
						ref="fileInput"
						type="file"
						multiple
						hidden
						@change="uploadFiles">
				</div>
			</section>
			<p v-if="form.mailServer?.state === 'company'" class="send-mail__hint">
				{{ t('faktura', 'Sent from {email}.', { email: form.mailServer.from }) }}
			</p>
			<p v-if="form.replyTo" class="send-mail__hint">
				{{ t('faktura', 'Replies go to {email}.', { email: form.replyTo }) }}
			</p>
			<p v-else class="send-mail__hint">
				{{ t('faktura', 'Your company has no e-mail address, so replies go to the address of this Nextcloud.') }}
			</p>
		</form>
	</AppDialog>
</template>

<script setup>
import { mdiClose, mdiFolderOutline, mdiUpload } from '@mdi/js'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AppDialog from '../components/AppDialog.vue'
import MailServerNote from '../components/MailServerNote.vue'
import { api, errorText, hasFieldErrors } from '../api.js'
import { formatSize } from '../backup/backup.js'
import { mailBlocked } from '../mail.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	documentId: { type: Number, default: null },
	/** Send a payment reminder instead of the document itself */
	dunningId: { type: Number, default: null },
})
const emit = defineEmits(['close', 'sent'])

const form = ref(null)
const busy = ref(false)
const error = ref('')
const errorCode = ref('')
const fieldErrors = ref({})
const fileInput = ref(null)

// As on the server, see lib/Mail/ExtraAttachments.php
const MAX_FILES = 10
const MAX_BYTES = 15 * 1024 * 1024
let nextKey = 0

/** What is wrong with the added files: known here already, else as the server said */
const filesError = computed(() => {
	const files = form.value?.files ?? []
	if (files.length > MAX_FILES) {
		return t('faktura', 'At most {1} files', { 1: MAX_FILES })
	}
	if (files.reduce((sum, f) => sum + f.size, 0) > MAX_BYTES) {
		return t('faktura', 'The added files are too large together (at most {1} MB)', { 1: 15 })
	}
	return fieldErrors.value.files ? t('faktura', fieldErrors.value.files) : ''
})

/** @param {Array<{name: string, size: number, path?: string, file?: File}>} files files to send along */
function addFiles(files) {
	delete fieldErrors.value.files
	form.value.files.push(...files.map((f) => ({ ...f, key: ++nextKey })))
}

/** @param {number} index position in the list of added files */
function removeFile(index) {
	delete fieldErrors.value.files
	form.value.files.splice(index, 1)
}

/** Adds files from Nextcloud; each only once. */
async function pickFiles() {
	let nodes
	try {
		nodes = await getFilePickerBuilder(t('faktura', 'Choose attachments'))
			.setMultiSelect(true)
			.addButton({ label: t('faktura', 'Add'), variant: 'primary', callback: () => {} })
			.build()
			.pickNodes()
	} catch {
		// closed without choosing
		return
	}
	addFiles(nodes
		.filter((node) => node.type === 'file' && !form.value.files.some((f) => f.path === node.path))
		.map((node) => ({ name: node.basename, size: node.size ?? 0, path: node.path })))
}

/** @param {Event} event change of the file input */
function uploadFiles(event) {
	addFiles([...event.target.files].map((file) => ({ name: file.name, size: file.size, file })))
	// so that the same file can be chosen again
	event.target.value = ''
}

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: busy.value ? t('faktura', 'Sending …') : t('faktura', 'Send'),
		variant: 'primary',
		disabled: !form.value || busy.value || mailBlocked(form.value.mailServer) || (!!filesError.value && !fieldErrors.value.files),
		callback: () => {
			send()
			// keep the dialog open until the server has answered
			return false
		},
	},
])

onMounted(async () => {
	try {
		const suggestion = props.dunningId
			? await api.dunning.mailSuggestion(props.companyId, props.dunningId)
			: await api.documents.mailSuggestion(props.companyId, props.documentId)
		form.value = { ...suggestion, copyToCompany: false, files: [] }
	} catch (e) {
		form.value = { to: '', cc: '', subject: '', body: '', attachments: [], replyTo: null, mailServer: null, copyToCompany: false, files: [] }
		error.value = errorText(e)
	}
})

/** Sends the e-mail; the dialog stays open on errors. */
async function send() {
	if (busy.value) {
		return
	}
	busy.value = true
	error.value = ''
	errorCode.value = ''
	fieldErrors.value = {}
	try {
		const { to, cc, subject, body, copyToCompany, files } = form.value
		const data = { to, cc, subject, body, copyToCompany }
		const result = props.dunningId
			? await api.dunning.sendMail(props.companyId, props.dunningId, data, files)
			: await api.documents.sendMail(props.companyId, props.documentId, data, files)
		emit('sent', result)
	} catch (e) {
		fieldErrors.value = e.fields ?? {}
		errorCode.value = e.code ?? ''
		error.value = hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.send-mail {
	/* room for the floating label of a first input; the dialog content clips at its top edge */
	padding-top: 8px;
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}

.send-mail__link {
	font-weight: bold;
	text-decoration: underline;
}

.send-mail__attachments li {
	display: flex;
	align-items: center;
	gap: 8px;
	min-height: var(--default-clickable-area);
}

.send-mail__file {
	overflow-wrap: anywhere;
}

.send-mail__add {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.send-mail__hint {
	color: var(--color-text-maxcontrast);
}
</style>
