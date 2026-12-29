<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- One customer at a glance: contact details, notes and all documents. -->
<template>
	<div class="customer-page">
		<EditorBar
			:backLabel="t('faktura', 'Customers')"
			:title="customer?.name ?? ''"
			:status="customer?.archived ? t('faktura', 'Archived') : ''"
			@back="$emit('close')">
			<NcButton v-if="customer" @click="edit">
				{{ isViewer ? t('faktura', 'Details') : t('faktura', 'Edit customer') }}
			</NcButton>
		</EditorBar>
		<div class="customer-page__body">
			<NcNoteCard v-if="error" type="error" :text="error" />
			<NcLoadingIcon v-else-if="!customer" :size="32" />
			<template v-else>
				<dl class="customer-page__details">
					<div v-for="detail in details" :key="detail.label">
						<dt>{{ detail.label }}</dt>
						<dd>
							<a v-if="detail.href" :href="detail.href">{{ detail.text }}</a>
							<template v-else>
								{{ detail.text }}
							</template>
						</dd>
					</div>
				</dl>
				<DocumentList
					:companyId="companyId"
					kind="all"
					:customer="customer"
					@open="(docId, type) => $emit('open', docId, type)" />
			</template>
		</div>
		<EntityDialog
			v-if="editing"
			v-model="editing"
			:name="isViewer ? t('faktura', 'Customer') : t('faktura', 'Edit customer')"
			:fields="fields"
			:errors="errors"
			:error="saveError"
			:preview="customerPreview(editing)"
			:archivable="!isViewer"
			:readonly="isViewer"
			isForm
			:buttons="dialogButtons"
			@submit="save"
			@update:open="(open) => { if (!open) editing = null }" />
	</div>
</template>

<script setup>
import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import EditorBar from '../components/EditorBar.vue'
import EntityDialog from '../components/EntityDialog.vue'
import DocumentList from '../documents/DocumentList.vue'
import { api, errorText } from '../api.js'
import { customerFields, customerPreview } from '../fields.js'
import { isViewer } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	id: { type: Number, required: true },
})

defineEmits(['close', 'open'])

const fields = customerFields()
const customer = ref(null)
const error = ref('')
const editing = ref(null)
const errors = ref({})
const saveError = ref('')
const saving = ref(false)

/** What is known about the customer; empty fields are left out */
const details = computed(() => {
	const c = customer.value
	const place = [c.postalCode, c.city].filter(Boolean).join(' ')
	return [
		{ label: t('faktura', 'Customer number'), text: c.customerNumber },
		{ label: t('faktura', 'Address'), text: [c.street, [place, c.countryCode].filter(Boolean).join(', ')].filter(Boolean).join('\n') },
		{ label: t('faktura', 'Contact person'), text: c.contactName },
		{ label: t('faktura', 'E-mail'), text: c.email, href: 'mailto:' + c.email },
		{ label: t('faktura', 'E-mail for invoices'), text: c.billingEmail, href: 'mailto:' + c.billingEmail },
		{ label: t('faktura', 'Phone'), text: c.phone, href: 'tel:' + (c.phone ?? '').replace(/[^\d+]/g, '') },
		{ label: t('faktura', 'VAT ID'), text: c.vatId },
		{ label: t('faktura', 'Notes'), text: c.notes },
	].filter((detail) => detail.text)
})

const dialogButtons = computed(() => [
	{ label: isViewer.value ? t('faktura', 'Close') : t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { editing.value = null } },
	// The submit event saves; save() closes the dialog itself, so it stays open with the server's errors
	{ label: t('faktura', 'Save'), type: 'submit', variant: 'primary', disabled: saving.value, callback: () => false },
].slice(0, isViewer.value ? 1 : 2))

/** Opens the customer data in the dialog */
function edit() {
	errors.value = {}
	saveError.value = ''
	editing.value = { ...customer.value }
}

/** Saves the dialog; it stays open when something is wrong */
async function save() {
	if (isViewer.value || saving.value) {
		return
	}
	saving.value = true
	errors.value = {}
	saveError.value = ''
	try {
		customer.value = await api.customers.update(props.companyId, props.id, editing.value)
		editing.value = null
		showSuccess(t('faktura', 'Saved'))
	} catch (e) {
		errors.value = e.fields ?? {}
		saveError.value = Object.keys(errors.value).length ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
	} finally {
		saving.value = false
	}
}

onMounted(async () => {
	try {
		customer.value = await api.customers.get(props.companyId, props.id)
	} catch (e) {
		error.value = errorText(e)
	}
})
</script>

<style scoped>
.customer-page__body {
	padding: 16px 24px 48px 56px;
}

.customer-page__details {
	display: flex;
	flex-wrap: wrap;
	gap: 12px 32px;
	margin: 0 0 24px;
}

/* Nextcloud puts terms and values side by side, with a fixed width and a lot of space around them */
.customer-page__details :is(dt, dd) {
	display: block;
	width: auto;
	margin: 0;
	padding: 0;
	text-align: start;
}

.customer-page__details dt {
	color: var(--color-text-maxcontrast);
}

.customer-page__details dd {
	max-width: 480px;
	white-space: pre-line;
	overflow-wrap: anywhere;
}

@media (max-width: 700px) {
	.customer-page__body {
		padding-inline: 0;
	}
}
</style>
