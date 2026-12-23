<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="mail-account">
		<h3>{{ t('faktura', 'Sender account') }}</h3>
		<p class="mail-account__hint">
			{{ t('faktura', 'Invoices, quotes and reminders are sent by e-mail from this account, e.g. from invoice@your-company.com. Without it they go out through the mail server of Nextcloud, with the address of this Nextcloud as sender.') }}
		</p>
		<NcNoteCard v-if="!canEdit" type="info" :text="t('faktura', 'Only owners can change the company settings.')" />
		<NcNoteCard v-if="!form && message" :type="message.type" :text="message.text" />
		<NcLoadingIcon v-else-if="!form" :size="32" />
		<fieldset v-else class="mail-account__form" :disabled="!canEdit || busy">
			<NcCheckboxRadioSwitch v-model="form.enabled" type="switch">
				{{ t('faktura', 'Send through an own e-mail account') }}
			</NcCheckboxRadioSwitch>
			<template v-if="form.enabled">
				<div v-if="inboxSources.length" class="mail-account__copy">
					<NcSelect
						v-model="copySource"
						:inputLabel="t('faktura', 'Take over from the receipt inbox')"
						:options="inboxSources"
						label="label"
						:placeholder="t('faktura', 'Mailbox')" />
					<p class="mail-account__hint">
						{{ t('faktura', 'Fills in server, user name and password of a mailbox from the receipt inbox. Please check the SMTP server afterwards.') }}
					</p>
				</div>
				<EntityForm v-model="form" :fields="fields" :errors="errors" />
				<p class="mail-account__hint">
					{{ form.saveSent
						? t('faktura', 'A copy of every sent e-mail is stored in this folder of the mailbox, with the same user name and password.')
						: t('faktura', 'Replies go to the e-mail address of the company (company data).') }}
				</p>
			</template>
			<NcNoteCard v-if="message" :type="message.type">
				<p>{{ message.text }}</p>
				<p v-if="message.detail" class="mail-account__detail">
					{{ message.detail }}
				</p>
			</NcNoteCard>
			<div class="mail-account__actions">
				<NcButton
					v-if="form.enabled"
					:disabled="busy"
					@click="test">
					{{ testing ? t('faktura', 'Testing the connection') : t('faktura', 'Test and send a test e-mail') }}
				</NcButton>
				<NcButton variant="primary" :disabled="busy" @click="save">
					{{ t('faktura', 'Save e-mail settings') }}
				</NcButton>
			</div>
		</fieldset>
	</section>
</template>

<script setup>
import { getCurrentUser } from '@nextcloud/auth'
import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import EntityForm from '../components/EntityForm.vue'
import { api, errorText, hasFieldErrors, withValues } from '../api.js'
import { defaultPort, mailAccountFields, smtpHostFor, testFailureText } from '../mail.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	canEdit: { type: Boolean, default: false },
})

const form = ref(null)
const errors = ref({})
const busy = ref(false)
const testing = ref(false)
const message = ref(null)
const folders = ref([])
const hasPassword = ref(false)
const inboxSources = ref([])
const copySource = ref(null)

const fields = computed(() => mailAccountFields(form.value, hasPassword.value || !!copySource.value, folders.value))

// A new encryption brings its usual port, unless a special one was entered
watch(() => form.value?.security, (now, before) => {
	if (before && form.value.port === defaultPort('smtp', before)) {
		form.value.port = defaultPort('smtp', now)
	}
})
watch(() => form.value?.imapSecurity, (now, before) => {
	if (before && form.value.imapPort === defaultPort('imap', before)) {
		form.value.imapPort = defaultPort('imap', now)
	}
})
watch(copySource, (source) => {
	if (!source) {
		return
	}
	const s = source.settings
	Object.assign(form.value, {
		host: smtpHostFor(s.host),
		username: s.username,
		fromAddress: form.value.fromAddress || (s.username.includes('@') ? s.username : ''),
		imapHost: s.host,
		imapPort: s.port,
		imapSecurity: s.security,
		verifyCertificate: s.verifyCertificate,
		password: '',
	})
})

onMounted(async () => {
	try {
		const data = await api.mailAccount.get(props.companyId)
		hasPassword.value = data.hasPassword
		form.value = { ...data, password: '' }
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
		return
	}
	try {
		const me = getCurrentUser()?.uid
		inboxSources.value = (await api.inbox.list(props.companyId))
			.filter((s) => s.type === 'imap' && s.userId === me && s.hasPassword)
			.map((s) => ({ id: s.id, label: `${s.name} (${s.settings.username})`, settings: s.settings }))
	} catch {
		// only a shortcut
	}
})

/** Settings to send: the password only when typed or taken over. */
function payload() {
	const { password, ...data } = form.value
	delete data.hasPassword
	if (password) {
		data.password = password
	} else if (copySource.value) {
		data.passwordFromInbox = copySource.value.id
	}
	return data
}

async function save() {
	busy.value = true
	errors.value = {}
	message.value = null
	try {
		const data = await api.mailAccount.save(props.companyId, payload())
		hasPassword.value = data.hasPassword
		form.value = { ...data, password: '' }
		copySource.value = null
		showSuccess(t('faktura', 'E-mail settings saved'))
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = { type: 'error', text: hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e) }
	} finally {
		busy.value = false
	}
}

async function test() {
	busy.value = true
	testing.value = true
	errors.value = {}
	message.value = null
	try {
		const result = await api.mailAccount.test(props.companyId, payload())
		folders.value = result.folders ?? []
		if (result.ok) {
			message.value = {
				type: result.sentFolderError ? 'warning' : 'success',
				text: t('faktura', 'The connection works. A test e-mail was sent to {email}.', { email: result.sentTo }),
				detail: result.sentFolderError
					? t('faktura', 'The copy could not be stored in the sent folder: {error}', { error: t('faktura', withValues(result.sentFolderError)) })
					: (form.value.saveSent
							? (result.folderCreated
									? t('faktura', 'The folder "{folder}" did not exist and was created; a copy is in it. If your mail program uses another folder for sent e-mails, choose it under "Folder for sent e-mails". Save the settings to use the account.', { folder: form.value.sentFolder })
									: t('faktura', 'A copy is in the folder "{folder}". Save the settings to use the account.', { folder: form.value.sentFolder }))
							: t('faktura', 'Save the settings to use the account.')),
			}
		} else {
			message.value = { type: 'error', text: testFailureText(result.kind, form.value.sentFolder), detail: t('faktura', withValues(result.message)) }
		}
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = { type: 'error', text: hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e) }
	} finally {
		busy.value = false
		testing.value = false
	}
}
</script>

<style scoped>
.mail-account {
	max-width: 900px;
}

.mail-account__form {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.mail-account__hint,
.mail-account__detail {
	color: var(--color-text-maxcontrast);
}

.mail-account__copy {
	max-width: 420px;
}

.mail-account__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}
</style>
