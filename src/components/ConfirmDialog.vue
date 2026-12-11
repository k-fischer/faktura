<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Confirmation dialog with room to breathe: left-aligned title, the question as
  text (optionally a list of consequences in .confirm-dialog__facts) and the
  buttons in a separate row. Attributes (buttons, @update:open) go to NcDialog;
  give "Cancel" variant 'tertiary' so the actual choices stand out.
-->
<template>
	<NcDialog
		:name="name"
		size="normal"
		dialogClasses="confirm-dialog"
		contentClasses="confirm-dialog__content">
		<slot />
	</NcDialog>
</template>

<script setup>
import NcDialog from '@nextcloud/vue/components/NcDialog'

defineProps({
	name: { type: String, required: true },
})
</script>

<style>
.modal-container:has(.confirm-dialog) {
	width: min(700px, calc(100vw - 32px)) !important;
	max-width: none !important;
}

.modal-container:has(.confirm-dialog) .modal-container__content {
	padding: 22px 28px 10px;
}

.modal-container:has(.confirm-dialog) .dialog__name {
	text-align: start;
	margin-inline: 0 40px;
	margin-block-end: 6px;
	font-weight: 600;
}

.confirm-dialog .confirm-dialog__content {
	padding-inline-end: 0;
	line-height: 1.55;
}

.confirm-dialog .confirm-dialog__content > p + p {
	margin-top: 10px;
}

.confirm-dialog__facts {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin: 14px 0 4px;
	padding: 14px 16px;
	border-radius: var(--border-radius-container, 12px);
	background-color: var(--color-background-hover);
	list-style: none;
}

.confirm-dialog__facts li {
	position: relative;
	padding-inline-start: 22px;
}

.confirm-dialog__facts li::before {
	content: '';
	position: absolute;
	inset-inline-start: 4px;
	top: 0.6em;
	width: 7px;
	height: 7px;
	border-radius: 50%;
	background-color: var(--color-primary-element);
}

.confirm-dialog .muted {
	margin-top: 14px;
	color: var(--color-text-maxcontrast);
}

.confirm-dialog .dialog__actions {
	gap: 10px;
	margin-block: 20px 8px !important;
	padding-inline: 0 !important;
}
</style>
