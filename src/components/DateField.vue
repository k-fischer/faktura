<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Date input that says in words what an empty value means ("Date of
  finalization") instead of showing the browser's "dd.mm.yyyy" mask.
  Clicking the hint turns it into a normal date input.
-->
<template>
	<span class="datefield" :class="{ 'datefield--error': error }">
		<button
			v-if="!modelValue && hint && !editing"
			:id="id"
			type="button"
			class="datefield__hint"
			:disabled="disabled"
			:aria-label="ariaLabel ? ariaLabel + ': ' + hint : hint"
			@click="edit">
			{{ hint }}
		</button>
		<input
			v-else
			:id="id"
			ref="input"
			type="date"
			class="datefield__input"
			:value="modelValue"
			:disabled="disabled"
			:aria-label="ariaLabel"
			:aria-invalid="error ? 'true' : undefined"
			@input="$emit('update:modelValue', $event.target.value)"
			@blur="editing = false">
	</span>
</template>

<script setup>
import { nextTick, ref } from 'vue'

defineProps({
	modelValue: { type: String, default: '' },
	/** Shown instead of an empty input, e.g. "Date of finalization" */
	hint: { type: String, default: '' },
	id: { type: String, default: undefined },
	ariaLabel: { type: String, default: undefined },
	error: { type: Boolean, default: false },
	disabled: { type: Boolean, default: false },
})
defineEmits(['update:modelValue'])

const editing = ref(false)
const input = ref(null)

/** Swaps the hint for the input and focuses it */
async function edit() {
	editing.value = true
	await nextTick()
	input.value?.focus()
	input.value?.showPicker?.()
}
</script>

<style scoped>
.datefield {
	display: inline-flex;
}

.datefield__hint,
.datefield__input {
	font: inherit;
	min-height: 34px;
	margin: 0;
	border-radius: var(--border-radius-large);
	padding: 4px 10px;
}

.datefield__hint {
	border: 1px solid transparent;
	background-color: var(--color-background-hover);
	color: var(--color-text-maxcontrast);
	cursor: pointer;
	text-align: start;
	font-weight: normal;
}

.datefield__hint:hover,
.datefield__hint:focus-visible {
	border-color: var(--color-primary-element);
	color: var(--color-main-text);
}

.datefield__input {
	border: 1px solid var(--color-border-maxcontrast);
	background-color: var(--color-main-background);
	color: var(--color-main-text);
	font-variant-numeric: tabular-nums;
	width: 8.4em;
	height: auto;
	padding-inline: 6px;
}

.datefield--error .datefield__input,
.datefield--error .datefield__hint {
	border-color: var(--color-error);
}
</style>
