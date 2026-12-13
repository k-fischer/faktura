<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Sticky head of an editor: back link, title with status, save state and the
  actions. Shared by the document and expense editors.
-->
<template>
	<header class="editorbar">
		<NcButton variant="tertiary" class="editorbar__back" @click="$emit('back')">
			<template #icon>
				<NcIconSvgWrapper :path="mdiArrowLeft" />
			</template>
			{{ backLabel }}
		</NcButton>
		<h2 class="editorbar__title">
			{{ title }}
		</h2>
		<span v-if="status" class="editorbar__pill" :class="statusClass ? 'editorbar__pill--' + statusClass : ''">{{ status }}</span>
		<span
			v-if="saveState"
			class="editorbar__pill"
			:class="'editorbar__save--' + saveState"
			role="status"
			aria-live="polite">
			{{ saveLabel }}
		</span>
		<span class="editorbar__spacer" />
		<div class="editorbar__actions">
			<slot />
		</div>
	</header>
</template>

<script setup>
import { mdiArrowLeft } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

const props = defineProps({
	backLabel: { type: String, required: true },
	title: { type: String, default: '' },
	status: { type: String, default: '' },
	/** e.g. "final", "paid" for a coloured pill */
	statusClass: { type: String, default: '' },
	/** "saved", "dirty", "saving", "error" or "" for read-only views */
	saveState: { type: String, default: '' },
})
defineEmits(['back'])

const saveLabel = computed(() => ({
	saved: '✓ ' + t('faktura', 'Saved'),
	dirty: '● ' + t('faktura', 'Unsaved changes'),
	saving: t('faktura', 'Saving …'),
	error: '! ' + t('faktura', 'Not saved'),
}[props.saveState] ?? ''))
</script>

<style scoped>
.editorbar {
	position: sticky;
	top: 0;
	z-index: 10;
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px 10px;
	/* the navigation toggle sits in the top left corner */
	padding: 8px 16px 8px 52px;
	background-color: var(--color-main-background);
	border-bottom: 1px solid var(--color-border);
}

.editorbar__title {
	margin: 0;
	font-size: 1.45em;
	font-weight: bold;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.editorbar__pill {
	display: inline-flex;
	align-items: center;
	padding: 1px 10px;
	border-radius: var(--border-radius-pill);
	background-color: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
	font-weight: 600;
	white-space: nowrap;
}

.editorbar__pill--final,
.editorbar__pill--paid,
.editorbar__pill--active {
	background-color: var(--color-success);
	color: var(--color-success-text, #fff);
}

.editorbar__save--saved {
	color: var(--color-text-maxcontrast);
	background-color: transparent;
	font-weight: normal;
}

.editorbar__save--dirty,
.editorbar__save--error {
	background-color: var(--color-warning);
	color: var(--color-warning-text, #000);
}

.editorbar__save--saving {
	background-color: transparent;
	font-weight: normal;
}

.editorbar__spacer {
	flex: 1;
}

@media (max-width: 600px) {
	.editorbar {
		padding-inline-end: 8px;
	}

	.editorbar__title {
		font-size: 1.2em;
		white-space: normal;
		overflow-wrap: anywhere;
	}

	.editorbar__spacer {
		display: none;
	}
}

.editorbar__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
</style>
