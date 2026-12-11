<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Confirmation dialog: the question as title, the consequences as a list in
  .fk-dialog__facts, buttons in their own row. Attributes (buttons,
  @update:open) go to NcDialog; give "Cancel" variant 'tertiary'.
-->
<template>
	<AppDialog :name="name" size="normal">
		<slot />
	</AppDialog>
</template>

<script setup>
import AppDialog from './AppDialog.vue'

defineProps({
	name: { type: String, required: true },
})
</script>
