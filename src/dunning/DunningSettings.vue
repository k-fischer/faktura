<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="dunning-settings">
		<h3>{{ t('faktura', 'Payment reminders') }}</h3>
		<p class="dunning-settings__hint">
			{{ t('faktura', 'Waiting days count from the due date for the first level and from the previous reminder for later levels. Fees and interest carry no VAT.') }}
		</p>
		<NcNoteCard v-if="message" :type="message.type" :text="message.text" />
		<NcLoadingIcon v-if="!form" :size="32" />
		<fieldset v-else class="dunning-settings__form" :disabled="!canEdit || busy">
			<div v-for="(level, i) in form.levels" :key="i" class="dunning-settings__level">
				<div class="dunning-settings__row">
					<span class="dunning-settings__number">{{ i + 1 }}.</span>
					<NcTextField v-model="level.name" :label="t('faktura', 'Name')" :error="!!errors[`levels.${i}.name`]" />
					<NcTextField
						v-model="level.days"
						type="number"
						min="0"
						:label="t('faktura', 'Waiting days')"
						:error="!!errors[`levels.${i}.days`]" />
					<NcTextField v-model="level.fee" :label="t('faktura', 'Fee')" :error="!!errors[`levels.${i}.fee`]" />
					<NcTextField
						v-model="level.deadlineDays"
						type="number"
						min="1"
						:label="t('faktura', 'Days to pay')"
						:error="!!errors[`levels.${i}.deadlineDays`]" />
					<NcButton
						v-if="form.levels.length > 1"
						variant="tertiary"
						:aria-label="t('faktura', 'Remove level')"
						@click="form.levels.splice(i, 1)">
						×
					</NcButton>
				</div>
				<NcTextArea
					v-model="level.text"
					:label="t('faktura', 'Letter text (empty: standard text)')"
					rows="3"
					resize="vertical" />
			</div>
			<p class="dunning-settings__hint">
				{{ t('faktura', 'Placeholders: {number}, {date}, {amount}, {open}, {total}, {deadline}.', {}, undefined, { escape: false }) }}
			</p>
			<NcButton v-if="form.levels.length < 5" variant="tertiary" @click="addLevel">
				{{ t('faktura', 'Add level') }}
			</NcButton>

			<NcTextField
				v-model="form.interestRate"
				class="dunning-settings__rate"
				:label="t('faktura', 'Default interest in % p.a. (empty: none)')"
				:error="!!errors.interestRate"
				:helperText="t('faktura', 'Statutory rates depend on the country and change with the base rate. Please check the current rate.')" />

			<NcButton
				v-if="canEdit"
				variant="primary"
				:disabled="busy"
				@click="save">
				{{ t('faktura', 'Save reminder settings') }}
			</NcButton>
		</fieldset>
	</section>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api, errorText, hasFieldErrors } from '../api.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	canEdit: { type: Boolean, default: false },
})

const form = ref(null)
const errors = ref({})
const message = ref(null)
const busy = ref(false)

/** @param {object} settings settings from the server */
function toForm(settings) {
	return {
		interestRate: settings.interestRate ?? '',
		levels: settings.levels.map((l) => ({ ...l, days: String(l.days), deadlineDays: String(l.deadlineDays), text: l.text ?? '' })),
	}
}

function addLevel() {
	const last = form.value.levels[form.value.levels.length - 1]
	form.value.levels.push({ name: '', days: '14', fee: last?.fee ?? '0', deadlineDays: '7', text: '' })
}

async function save() {
	busy.value = true
	errors.value = {}
	message.value = null
	try {
		const data = {
			interestRate: form.value.interestRate === '' ? null : form.value.interestRate,
			levels: form.value.levels.map((l) => ({ ...l, text: l.text === '' ? null : l.text })),
		}
		form.value = toForm(await api.dunning.updateSettings(props.companyId, data))
		message.value = { type: 'success', text: t('faktura', 'Saved') }
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = { type: 'error', text: hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e) }
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	try {
		form.value = toForm(await api.dunning.settings(props.companyId))
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
	}
})
</script>

<style scoped>
.dunning-settings {
	margin-top: 32px;
}

.dunning-settings h3 {
	margin: 0 0 4px;
}

.dunning-settings__hint {
	color: var(--color-text-maxcontrast);
	margin-bottom: 8px;
}

.dunning-settings__form {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 900px;
}

.dunning-settings__level {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding-bottom: 12px;
	border-bottom: 1px solid var(--color-border);
}

.dunning-settings__row {
	display: grid;
	grid-template-columns: 24px 2fr 1fr 1fr 1fr 44px;
	gap: 8px;
	align-items: end;
}

.dunning-settings__number {
	padding-bottom: 10px;
}

.dunning-settings__rate {
	max-width: 420px;
}

@media (max-width: 700px) {
	.dunning-settings__row {
		grid-template-columns: 1fr 1fr;
	}
}
</style>
