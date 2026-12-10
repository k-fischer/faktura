<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog
		:name="mandate ? t('faktura', 'Edit mandate') : t('faktura', 'New SEPA mandate')"
		size="normal"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<form class="mandate" @submit.prevent="save">
			<NcNoteCard v-if="error" type="error" :text="error" />
			<NcNoteCard v-if="locked" type="info">
				{{ t('faktura', 'This mandate was already used for a direct debit. The signature date can no longer be changed. A new IBAN or mandate reference is reported to the banks with the next collection (mandate amendment).') }}
			</NcNoteCard>
			<NcNoteCard v-if="mandate?.amendedFromReference" type="warning">
				{{ t('faktura', 'Changed mandate reference, reported with the next collection. Previous reference: {reference}', { reference: mandate.amendedFromReference }) }}
			</NcNoteCard>
			<NcNoteCard v-if="mandate?.amendedFromCreditorId" type="warning">
				{{ t('faktura', 'Changed creditor ID, reported with the next collection. Previous creditor ID: {id}', { id: mandate.amendedFromCreditorId }) }}
			</NcNoteCard>
			<NcNoteCard v-if="mandate?.amendedFromIban" type="warning">
				{{ t('faktura', 'Changed account, reported with the next collection. Previous IBAN: {iban}', { iban: formatIban(mandate.amendedFromIban) }) }}
			</NcNoteCard>
			<NcSelect
				v-model="customer"
				:inputLabel="t('faktura', 'Customer')"
				:options="customers"
				:disabled="!!mandate"
				:loading="searching"
				:filterable="false"
				label="name"
				@search="search"
				@update:modelValue="onCustomer" />
			<p v-if="fields.customerId" class="mandate__error">
				{{ t('faktura', fields.customerId) }}
			</p>
			<NcTextField
				v-model="form.debtorName"
				:label="t('faktura', 'Account holder')"
				:error="!!fields.debtorName"
				:helperText="fields.debtorName ? t('faktura', fields.debtorName) : ''" />
			<NcTextField
				v-model="form.debtorIban"
				label="IBAN"
				:error="!!fields.debtorIban"
				:helperText="fields.debtorIban ? t('faktura', fields.debtorIban) : ''" />
			<NcTextField
				v-model="form.debtorBic"
				:label="t('faktura', 'BIC (optional)')"
				:error="!!fields.debtorBic"
				:helperText="fields.debtorBic ? t('faktura', fields.debtorBic) : t('faktura', 'Only needed for accounts outside the EEA')" />
			<NcTextField
				v-model="form.mandateReference"
				:label="t('faktura', 'Mandate reference')"
				:error="!!fields.mandateReference"
				:helperText="fields.mandateReference ? t('faktura', fields.mandateReference) : t('faktura', 'Leave empty to use the customer number')" />
			<NcTextField
				v-model="form.signedOn"
				type="date"
				:label="t('faktura', 'Signed on')"
				:disabled="locked"
				:error="!!fields.signedOn"
				:helperText="fields.signedOn ? t('faktura', fields.signedOn) : ''" />
			<NcSelect
				v-model="form.mandateType"
				:inputLabel="t('faktura', 'Mandate type')"
				:options="typeOptions"
				:reduce="(o) => o.value"
				:disabled="locked"
				:clearable="false" />
			<NcSelect
				v-model="form.scheme"
				:inputLabel="t('faktura', 'Scheme')"
				:options="schemeOptions"
				:reduce="(o) => o.value"
				:disabled="locked"
				:clearable="false" />
			<p v-if="fields.scheme" class="mandate__error">
				{{ t('faktura', fields.scheme) }}
			</p>
		</form>
	</NcDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, onMounted, reactive, ref } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api } from '../api.js'
import { formatIban } from '../sepa.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** mandate to edit, null for a new one */
	mandate: { type: Object, default: null },
})
const emit = defineEmits(['close', 'saved'])

const typeOptions = [
	{ value: 'recurring', label: t('faktura', 'Recurring') },
	{ value: 'one_off', label: t('faktura', 'One-off') },
]
const schemeOptions = [
	{ value: 'CORE', label: t('faktura', 'SEPA Core (consumers and businesses)') },
	{ value: 'B2B', label: t('faktura', 'SEPA B2B (businesses only)') },
]

const locked = computed(() => !!props.mandate?.used)
const customers = ref([])
const customer = ref(null)
const searching = ref(false)
const busy = ref(false)
const error = ref('')
const fields = ref({})
const form = reactive({
	debtorName: props.mandate?.debtorName ?? '',
	debtorIban: formatIban(props.mandate?.debtorIban ?? ''),
	debtorBic: props.mandate?.debtorBic ?? '',
	mandateReference: props.mandate?.mandateReference ?? '',
	signedOn: props.mandate?.signedOn ?? new Date().toISOString().slice(0, 10),
	mandateType: props.mandate?.mandateType ?? 'recurring',
	scheme: props.mandate?.scheme ?? 'CORE',
})

async function search(query) {
	searching.value = true
	try {
		customers.value = await api.customers.list(props.companyId, query || undefined)
	} catch {
		customers.value = []
	} finally {
		searching.value = false
	}
}

onMounted(async () => {
	if (props.mandate) {
		customer.value = { id: props.mandate.customerId, name: props.mandate.customerName ?? '' }
	} else {
		await search('')
	}
})

function onCustomer(c) {
	if (c && !form.debtorName) {
		form.debtorName = c.name
	}
	if (c?.kind === 'consumer') {
		form.scheme = 'CORE'
	}
}

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), callback: () => emit('close') },
	{
		label: t('faktura', 'Save'),
		variant: 'primary',
		disabled: busy.value || !customer.value,
		callback: () => {
			save()
			return false
		},
	},
])

async function save() {
	busy.value = true
	error.value = ''
	fields.value = {}
	const data = { ...form, customerId: customer.value?.id }
	try {
		const saved = props.mandate
			? await api.sepa.updateMandate(props.companyId, props.mandate.id, data)
			: await api.sepa.createMandate(props.companyId, data)
		emit('saved', saved)
	} catch (e) {
		fields.value = e.fields ?? {}
		error.value = Object.keys(fields.value).length ? '' : e.message
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.mandate {
	/* room for the floating label of a first input; the dialog content clips at its top edge */
	padding-top: 8px;
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding-bottom: 8px;
}

.mandate__error {
	color: var(--color-error-text, var(--color-error));
	margin: 0;
}
</style>
