<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Deletes a company: says what has to be kept by law and where the backup goes, and asks for the name -->
<template>
	<div class="delete-company">
		<h3>{{ t('faktura', 'Delete company') }}</h3>
		<p class="delete-company__muted">
			{{ t('faktura', 'Deletes all data of this company in Faktura. A backup is stored in the files first.') }}
		</p>
		<NcButton variant="error" :disabled="loading" @click="ask">
			{{ t('faktura', 'Delete company') }}
		</NcButton>

		<AppDialog
			v-if="found"
			:name="t('faktura', 'Delete company?')"
			:busy="deleting"
			size="small"
			:buttons="buttons"
			@update:open="(open) => { if (!open && !deleting) close() }">
			<NcNoteCard v-if="kept.length" type="warning">
				<p>
					{{ t('faktura', 'This company has records that must be kept by law, as a rule for {years} years: {list}.', { years: found.retentionYears, list: kept.join(', ') }) }}
				</p>
				<p>{{ t('faktura', 'If this was more than a test, keep the backup and the files.') }}</p>
			</NcNoteCard>
			<ul class="fk-dialog__facts">
				<li>{{ t('faktura', 'All data of the company in Faktura is deleted, including the audit log and all settings.') }}</li>
				<li>
					{{ found.archiveUser
						? t('faktura', 'A backup is stored in "{folder}" in the files of {user} first. The company can be restored from it.', { folder: found.backupFolder, user: found.archiveUser }, undefined, { escape: false })
						: t('faktura', 'A backup is stored in "{folder}" in your files first. The company can be restored from it.', { folder: found.backupFolder }, undefined, { escape: false }) }}
				</li>
				<li>{{ t('faktura', 'Invoices, receipts and backups in the files are not deleted.') }}</li>
				<li v-if="found.otherMembers">
					{{ n('faktura', '%n other member loses access and is notified.', '%n other members lose access and are notified.', found.otherMembers) }}
				</li>
			</ul>
			<div class="delete-company__name">
				<NcTextField
					v-model="name"
					:label="t('faktura', 'To confirm, enter the name: {name}', { name: company.name }, undefined, { escape: false })"
					:disabled="deleting"
					autocomplete="off" />
			</div>
			<NcNoteCard
				v-if="error"
				v-reveal="error"
				type="error"
				:text="error" />
		</AppDialog>
	</div>
</template>

<script setup>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText } from '../api.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	company: { type: Object, required: true },
})
const emit = defineEmits(['deleted'])

const loading = ref(false)
const deleting = ref(false)
/** what the company holds, see CompanyDeletionService::preview(); null while the dialog is closed */
const found = ref(null)
const name = ref('')
const error = ref('')

const kept = computed(() => [
	found.value.invoices && n('faktura', '%n invoice', '%n invoices', found.value.invoices),
	found.value.expenses && n('faktura', '%n booked expense', '%n booked expenses', found.value.expenses),
	found.value.cashEntries && n('faktura', '%n cash book entry', '%n cash book entries', found.value.cashEntries),
].filter(Boolean))

async function ask() {
	loading.value = true
	try {
		found.value = await api.companies.deletion(props.company.id)
	} catch (e) {
		showError(errorText(e))
	} finally {
		loading.value = false
	}
}

function close() {
	found.value = null
	name.value = ''
	error.value = ''
}

async function remove() {
	deleting.value = true
	error.value = ''
	try {
		const { backup } = await api.companies.remove(props.company.id, name.value)
		showSuccess(t('faktura', 'Company deleted. Backup: {file}', { file: backup }, undefined, { escape: false }))
		emit('deleted')
	} catch (e) {
		error.value = errorText(e)
	} finally {
		deleting.value = false
	}
}

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', disabled: deleting.value, callback: close },
	{
		label: deleting.value ? t('faktura', 'Backing up and deleting') : t('faktura', 'Delete company'),
		variant: 'error',
		disabled: deleting.value || name.value.trim() !== props.company.name.trim(),
		callback: () => {
			remove()
			return false
		},
	},
])
</script>

<style scoped>
.delete-company {
	margin-top: 48px;
	padding-top: 16px;
	border-top: 1px solid var(--color-border);
}

.delete-company h3 {
	margin: 0 0 4px;
}

.delete-company__muted {
	margin-bottom: 12px;
	color: var(--color-text-maxcontrast);
}

.delete-company__name {
	margin-top: 16px;
}
</style>
