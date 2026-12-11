<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcNoteCard v-if="text" :type="blocking ? 'error' : 'warning'">
		<p>{{ text }}</p>
		<p v-if="status.settingsUrl">
			<a
				:href="status.settingsUrl"
				target="_blank"
				rel="noopener"
				class="mail-server-note__link">
				{{ t('faktura', 'Set up the mail server') }} ↗
			</a>
		</p>
		<p v-else-if="blocking">
			{{ t('faktura', 'Please ask the administrator of this Nextcloud to enter a mail server under Administration settings > Basic settings > Email server.') }}
		</p>
		<p v-if="blocking">
			{{ t('faktura', 'Or send through an own e-mail account of the company:') }}
			<a href="#/settings/mail" class="mail-server-note__link">{{ t('faktura', 'Company settings › E-mail') }}</a>
		</p>
	</NcNoteCard>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { mailBlocked } from '../mail.js'

const props = defineProps({
	/** { state, canConfigure, settingsUrl } from the server */
	status: { type: Object, default: null },
})

const blocking = computed(() => mailBlocked(props.status))
const text = computed(() => {
	switch (props.status?.state) {
		case 'missing':
			return t('faktura', 'No mail server is set up in this Nextcloud yet, so Faktura cannot send e-mails.')
		case 'disabled':
			return t('faktura', 'Sending e-mails is switched off in this Nextcloud.')
		case 'unverified':
			return t('faktura', 'The mail server settings of this Nextcloud have not been confirmed with a test e-mail. If sending fails, send a test e-mail there first.')
		default:
			return ''
	}
})
</script>

<style scoped>
.mail-server-note__link {
	font-weight: bold;
	text-decoration: underline;
}
</style>
