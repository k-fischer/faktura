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
	<div class="entity-form" :class="{ 'entity-form--tabbed': tabbed }">
		<div v-if="tabbed && groups.length > 1" class="entity-form__tabs" role="tablist">
			<button
				v-for="(group, i) in groups"
				:key="group.key"
				type="button"
				role="tab"
				class="entity-form__tab"
				:class="{ 'entity-form__tab--active': i === activeTab }"
				:aria-selected="i === activeTab ? 'true' : 'false'"
				@click="activeTab = i">
				{{ group.label }}
				<span v-if="groupHasError(group)" class="entity-form__tab-error" :aria-label="t('faktura', 'has errors')">!</span>
			</button>
		</div>
		<div
			class="entity-form__grid"
			:role="tabbed && groups.length > 1 ? 'tabpanel' : undefined"
			@focusin="onFocus"
			@focusout="focused = null">
			<template v-for="field in visibleFields" :key="field.key">
				<h3 v-if="field.type === 'section'" class="entity-form__section">
					{{ field.label }}
				</h3>
				<NcSelect
					v-else-if="field.type === 'select'"
					class="entity-form__field"
					:class="{ 'entity-form__field--wide': field.wide }"
					:data-key="field.key"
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
					:data-key="field.key"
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
					:data-key="field.key"
					:type="field.type ?? 'text'"
					:label="label(field)"
					:modelValue="modelValue[field.key] ?? ''"
					:error="!!errors[field.key]"
					:helperText="errorText(field)"
					:inputmode="field.inputmode"
					@update:modelValue="set(field.key, $event)" />
			</template>
		</div>
	</div>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'

const props = defineProps({
	fields: { type: Array, required: true },
	modelValue: { type: Object, required: true },
	errors: { type: Object, default: () => ({}) },
	/** one tab per section instead of one long form */
	tabbed: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue'])

/** Field key that has the focus: its helper text is shown only then */
const focused = ref(null)
const activeTab = ref(0)

/** Fields split at their section headings */
const groups = computed(() => {
	const result = []
	for (const field of props.fields) {
		if (field.type === 'section' || result.length === 0) {
			result.push({ key: field.key, label: field.type === 'section' ? field.label : t('faktura', 'General'), fields: [] })
			if (field.type === 'section') {
				continue
			}
		}
		result.at(-1).fields.push(field)
	}
	return result
})

const visibleFields = computed(() => (props.tabbed && groups.value.length > 1
	? groups.value[Math.min(activeTab.value, groups.value.length - 1)].fields
	: props.fields))

/** @param {{fields: object[]}} group tab */
function groupHasError(group) {
	return group.fields.some((f) => props.errors[f.key])
}

// After a failed save, show the first tab with an error
watch(() => props.errors, () => {
	const i = groups.value.findIndex(groupHasError)
	if (props.tabbed && i >= 0) {
		activeTab.value = i
	}
})

/** @param {FocusEvent} event focus inside the form */
function onFocus(event) {
	focused.value = event.target.closest('[data-key]')?.dataset.key ?? null
}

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
	if (props.errors[field.key]) {
		return t('faktura', props.errors[field.key])
	}
	return focused.value === field.key ? (field.helper ?? '') : ''
}
</script>

<style scoped>
.entity-form {
	/* room for the floating label of a first input; the dialog content clips at its top edge */
	padding-top: 8px;
}

.entity-form__grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
	gap: 12px 16px;
	align-items: start;
}

.entity-form--tabbed .entity-form__grid {
	min-height: 260px;
	align-content: start;
}

.entity-form__tabs {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin-bottom: 16px;
}

.entity-form__tab {
	margin: 0;
	padding: 4px 14px;
	min-height: 34px;
	border: none;
	border-radius: var(--border-radius-pill);
	background-color: var(--color-background-dark);
	color: var(--color-main-text);
	font-weight: normal;
	cursor: pointer;
}

.entity-form__tab:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.entity-form__tab:hover {
	background-color: var(--color-background-hover);
}

.entity-form .entity-form__tab--active,
.entity-form .entity-form__tab--active:hover,
.entity-form .entity-form__tab--active:focus {
	background-color: var(--color-primary-element);
	color: var(--color-primary-element-text);
}

.entity-form__tab-error {
	display: inline-grid;
	place-items: center;
	width: 18px;
	height: 18px;
	margin-inline-start: 4px;
	border-radius: 50%;
	background-color: var(--color-error);
	color: #fff;
	font-size: 0.8em;
	font-weight: bold;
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
