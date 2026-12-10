<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Renders a form from a field list, so the master data forms share layout,
  error display and input handling.
  Field: { key, label, type: 'text'|'email'|'textarea'|'select'|'switch'|'number'|'section', options, required, wide, helper }
-->
<template>
	<div class="entity-form">
		<template v-for="field in fields" :key="field.key">
			<h3 v-if="field.type === 'section'" class="entity-form__section">
				{{ field.label }}
			</h3>
			<NcSelect
				v-else-if="field.type === 'select'"
				class="entity-form__field"
				:class="{ 'entity-form__field--wide': field.wide }"
				:inputLabel="label(field)"
				:options="field.options"
				:modelValue="field.options.find((o) => o.value === modelValue[field.key]) ?? null"
				:clearable="!field.required"
				label="label"
				@update:modelValue="set(field.key, $event?.value ?? null)" />
			<NcCheckboxRadioSwitch
				v-else-if="field.type === 'switch'"
				class="entity-form__field entity-form__field--wide"
				type="switch"
				:modelValue="!!modelValue[field.key]"
				@update:modelValue="set(field.key, $event)">
				{{ field.label }}
			</NcCheckboxRadioSwitch>
			<NcTextArea
				v-else-if="field.type === 'textarea'"
				class="entity-form__field entity-form__field--wide"
				:label="label(field)"
				:modelValue="modelValue[field.key] ?? ''"
				:error="!!errors[field.key]"
				:helperText="errorText(field)"
				resize="vertical"
				@update:modelValue="set(field.key, $event)" />
			<NcTextField
				v-else
				class="entity-form__field"
				:class="{ 'entity-form__field--wide': field.wide }"
				:type="field.type ?? 'text'"
				:label="label(field)"
				:modelValue="modelValue[field.key] ?? ''"
				:error="!!errors[field.key]"
				:helperText="errorText(field)"
				:inputmode="field.inputmode"
				@update:modelValue="set(field.key, $event)" />
		</template>
	</div>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'

const props = defineProps({
	fields: { type: Array, required: true },
	modelValue: { type: Object, required: true },
	errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['update:modelValue'])

/**
 *
 * @param {string} key field key
 * @param {*} value new value
 */
function set(key, value) {
	emit('update:modelValue', { ...props.modelValue, [key]: value })
}

/**
 *
 * @param {object} field field definition
 */
function label(field) {
	return field.required ? field.label + ' *' : field.label
}

/**
 *
 * @param {object} field field definition
 */
function errorText(field) {
	// Server messages are English source strings, translated here
	return props.errors[field.key] ? t('faktura', props.errors[field.key]) : (field.helper ?? '')
}
</script>

<style scoped>
.entity-form {
	/* room for the floating label of a first input; the dialog content clips at its top edge */
	padding-top: 8px;
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
	gap: 12px 16px;
	align-items: start;
}

.entity-form__section {
	grid-column: 1 / -1;
	margin: 12px 0 0;
	font-size: 1.1em;
}

.entity-form__field {
	margin: 0 !important;
}

.entity-form__field--wide {
	grid-column: 1 / -1;
}
</style>
