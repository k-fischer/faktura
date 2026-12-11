<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Editable list of bank accounts (holder, IBAN, BIC) of a customer -->
<template>
	<div class="bank-accounts">
		<div v-for="(account, i) in rows" :key="i" class="bank-accounts__row">
			<span class="bank-accounts__index" aria-hidden="true">{{ i + 1 }}</span>
			<NcTextField
				class="bank-accounts__holder"
				:label="t('faktura', 'Account holder')"
				:modelValue="account.holder ?? ''"
				:error="!!error(i, 'holder')"
				:helperText="error(i, 'holder')"
				@update:modelValue="update(i, 'holder', $event)" />
			<NcTextField
				class="bank-accounts__iban"
				label="IBAN *"
				:modelValue="formatIban(account.iban ?? '')"
				:error="!!error(i, 'iban')"
				:helperText="error(i, 'iban')"
				@update:modelValue="update(i, 'iban', $event)" />
			<NcTextField
				class="bank-accounts__bic"
				:label="t('faktura', 'BIC (optional)')"
				:modelValue="account.bic ?? ''"
				:error="!!error(i, 'bic')"
				:helperText="error(i, 'bic')"
				@update:modelValue="update(i, 'bic', $event)" />
			<NcButton
				variant="tertiary"
				:aria-label="t('faktura', 'Remove account')"
				:title="t('faktura', 'Remove account')"
				@click="remove(i)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiClose" />
				</template>
			</NcButton>
		</div>
		<p v-if="rows.length === 0" class="bank-accounts__empty">
			{{ t('faktura', 'No account yet. Accounts saved here can be picked when you record a SEPA mandate.') }}
		</p>
		<p v-if="errors.bankAccounts" class="bank-accounts__error">
			{{ t('faktura', errors.bankAccounts) }}
		</p>
		<NcButton variant="secondary" @click="add">
			<template #icon>
				<NcIconSvgWrapper :path="mdiPlus" />
			</template>
			{{ t('faktura', 'Add account') }}
		</NcButton>
	</div>
</template>

<script setup>
import { mdiClose, mdiPlus } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { formatIban } from '../sepa.js'

const props = defineProps({
	modelValue: { type: Array, default: () => [] },
	/** form errors; rows use the keys "bankAccounts.<index>.<field>" */
	errors: { type: Object, default: () => ({}) },
	/** name of the customer, suggested as holder of a new account */
	holder: { type: String, default: '' },
})

const emit = defineEmits(['update:modelValue'])

const rows = computed(() => props.modelValue ?? [])

/**
 * @param {number} i row
 * @param {string} field holder, iban or bic
 */
function error(i, field) {
	const message = props.errors[`bankAccounts.${i}.${field}`]
	return message ? t('faktura', message) : ''
}

/**
 * @param {number} i row
 * @param {string} field holder, iban or bic
 * @param {string} value input
 */
function update(i, field, value) {
	emit('update:modelValue', rows.value.map((row, k) => (k === i ? { ...row, [field]: field === 'iban' ? value.replace(/\s+/g, '').toUpperCase() : value } : row)))
}

/** Adds an empty row with the customer name as holder */
function add() {
	emit('update:modelValue', [...rows.value, { holder: props.holder, iban: '', bic: '' }])
}

/** @param {number} i row */
function remove(i) {
	emit('update:modelValue', rows.value.filter((_, k) => k !== i))
}
</script>

<style scoped>
.bank-accounts {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 12px;
	container-type: inline-size;
	width: 100%;
}

.bank-accounts__row {
	display: grid;
	grid-template-columns: 24px minmax(0, 3fr) minmax(0, 4fr) minmax(0, 2fr) 44px;
	gap: 12px;
	align-items: start;
	width: 100%;
}

.bank-accounts__row > * {
	margin: 0 !important;
}

.bank-accounts__index {
	display: grid;
	place-items: center;
	width: 24px;
	height: 24px;
	margin-top: 8px !important;
	border-radius: 50%;
	background-color: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
}

.bank-accounts__iban :deep(input) {
	font-variant-numeric: tabular-nums;
	letter-spacing: 0.02em;
}

.bank-accounts__empty {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.bank-accounts__error {
	margin: 0;
	color: var(--color-error-text, var(--color-error));
}

@container (max-width: 560px) {
	.bank-accounts__row {
		grid-template-columns: 24px minmax(0, 1fr) 44px;
	}

	.bank-accounts__holder,
	.bank-accounts__iban,
	.bank-accounts__bic {
		grid-column: 2;
	}
}
</style>
