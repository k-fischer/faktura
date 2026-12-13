<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="payments">
		<div class="payments__header">
			<h3>{{ t('faktura', 'Payments') }}</h3>
			<span class="badge" :class="'badge--' + state.paymentStatus">{{ paymentStatusLabel(state.paymentStatus) }}</span>
			<span class="payments__open">
				{{ t('faktura', 'Open: {amount}', { amount: formatMoney(state.openAmount, document.currency) }) }}
			</span>
		</div>

		<table v-if="state.payments.length" class="payments__table">
			<tbody>
				<tr v-for="p in state.payments" :key="p.id">
					<td>{{ formatDate(p.paidOn) }}</td>
					<td>
						{{ paymentMethodLabel(p.method) }}
						<span v-if="accounts.length > 1 && accountName(p.bankAccountId)" class="payments__account">· {{ accountName(p.bankAccountId) }}</span>
					</td>
					<td>{{ p.reference }}</td>
					<td class="num">
						{{ formatMoney(p.amount, document.currency) }}
					</td>
					<td class="payments__remove">
						<NcButton
							v-if="!isViewer"
							variant="tertiary"
							:aria-label="t('faktura', 'Delete payment')"
							:disabled="busy"
							@click="remove(p)">
							×
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>
		<p v-if="credited > 0" class="payments__hint">
			{{ t('faktura', 'Corrections (credit notes) settle {amount} of this invoice.', { amount: formatMoney(credited, document.currency) }) }}
		</p>

		<form v-if="!isViewer && document.type === 'invoice' && state.openAmount > 0" class="payments__form" @submit.prevent="add">
			<NcTextField
				v-model="form.amount"
				:label="t('faktura', 'Amount')"
				:error="!!fieldErrors.amount"
				:helperText="fieldErrors.amount ? t('faktura', fieldErrors.amount) : ''" />
			<NcTextField
				v-model="form.paidOn"
				type="date"
				:label="t('faktura', 'Paid on')"
				:error="!!fieldErrors.paidOn" />
			<NcSelect
				v-model="form.method"
				class="payments__method"
				:inputLabel="t('faktura', 'Method')"
				:options="paymentMethodOptions()"
				:reduce="(o) => o.value"
				:clearable="false" />
			<NcSelect
				v-if="activeAccounts.length > 1 && form.method !== 'cash'"
				v-model="form.bankAccountId"
				class="payments__method"
				:inputLabel="t('faktura', 'Paid to account')"
				:placeholder="t('faktura', 'No bank account')"
				:options="activeAccounts.map((a) => ({ value: a.id, label: a.name }))"
				:reduce="(o) => o.value" />
			<NcTextField v-model="form.reference" :label="t('faktura', 'Reference')" />
			<NcButton type="submit" :disabled="busy">
				{{ t('faktura', 'Record payment') }}
			</NcButton>
		</form>

		<template v-if="document.type === 'invoice'">
			<h3 class="payments__subtitle">
				{{ t('faktura', 'Payment reminders') }}
			</h3>
			<ul v-if="reminders.length" class="payments__reminders">
				<li v-for="r in reminders" :key="r.id">
					<a :href="api.dunning.pdfUrl(companyId, r.id)" target="_blank">
						{{ t('faktura', 'Level {level} of {date}', { level: r.level, date: formatDate(r.issueDate) }) }}
					</a>
					· {{ t('faktura', 'pay by {date}', { date: formatDate(r.deadline) }) }}
					· {{ formatMoney(r.total, document.currency) }}
					<span v-if="r.sentAt"> · {{ t('faktura', 'sent') }}</span>
					<NcButton v-else-if="!isViewer" variant="tertiary" @click="mailing = r.id">
						{{ t('faktura', 'Send by e-mail') }}
					</NcButton>
				</li>
			</ul>
			<p v-else class="payments__hint">
				{{ t('faktura', 'No reminders yet.') }}
			</p>
			<NcButton v-if="!isViewer && overdue && state.openAmount > 0" :disabled="busy" @click="remind">
				{{ reminders.length ? t('faktura', 'Create next reminder') : t('faktura', 'Create payment reminder') }}
			</NcButton>
		</template>

		<SendMailDialog
			v-if="mailing"
			:companyId="companyId"
			:dunningId="mailing"
			@close="mailing = null"
			@sent="onSent" />
	</section>
</template>

<script setup>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import SendMailDialog from './SendMailDialog.vue'
import { api, errorText, hasFieldErrors } from '../api.js'
import { formatDate, localToday } from '../documents.js'
import { formatMoney, paymentMethodLabel, paymentMethodOptions, paymentStatusLabel } from '../dunning.js'
import { centsToDecimal } from '../money.js'
import { isViewer } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	document: { type: Object, required: true },
})

/** "changed": payments were added or removed */
const emit = defineEmits(['changed'])

const today = localToday
const state = ref({
	payments: [],
	paidTotal: props.document.paidTotal ?? 0,
	paymentStatus: props.document.paymentStatus ?? 'open',
	openAmount: Math.max(0, props.document.grossTotal - (props.document.paidTotal ?? 0)),
})
const reminders = ref([])
const form = ref({ amount: '', paidOn: today(), method: 'transfer', reference: '', bankAccountId: null })
const accounts = ref([])
const activeAccounts = computed(() => accounts.value.filter((a) => !a.archived))

/** @param {number|null} id bank account id */
function accountName(id) {
	return accounts.value.find((a) => a.id === id)?.name ?? ''
}
const fieldErrors = ref({})
const busy = ref(false)
const mailing = ref(null)

const credited = computed(() => state.value.paidTotal - state.value.payments.reduce((sum, p) => sum + p.amount, 0))
const overdue = computed(() => !!props.document.dueDate && props.document.dueDate.slice(0, 10) < today())

/** @param {object} result payment state from the server */
function apply(result) {
	const changed = state.value.paymentStatus !== undefined && JSON.stringify(state.value.payments) !== JSON.stringify(result.payments)
	state.value = result
	if (changed) {
		emit('changed')
	}
	form.value.amount = result.openAmount > 0 ? centsToDecimal(result.openAmount) : ''
}

async function loadAccounts() {
	try {
		accounts.value = await api.bank.accounts(props.companyId)
	} catch {
		accounts.value = []
	}
	// One account: payments go there without asking
	if (activeAccounts.value.length === 1) {
		form.value.bankAccountId = activeAccounts.value[0].id
	}
}

async function load() {
	loadAccounts()
	try {
		apply(await api.payments.list(props.companyId, props.document.id))
		if (props.document.type === 'invoice') {
			reminders.value = await api.dunning.history(props.companyId, props.document.id)
		}
	} catch (e) {
		showError(errorText(e))
	}
}

async function add() {
	busy.value = true
	fieldErrors.value = {}
	try {
		const data = { ...form.value }
		if (data.method === 'cash') {
			data.bankAccountId = null
		}
		apply(await api.payments.create(props.companyId, props.document.id, data))
		form.value.reference = ''
		showSuccess(t('faktura', 'Payment recorded'))
	} catch (e) {
		fieldErrors.value = e.fields ?? {}
		if (!hasFieldErrors(e)) {
			showError(errorText(e))
		}
	} finally {
		busy.value = false
	}
}

/** @param {object} payment payment to delete */
async function remove(payment) {
	if (!window.confirm(t('faktura', 'Delete this payment?'))) {
		return
	}
	busy.value = true
	try {
		apply(await api.payments.remove(props.companyId, props.document.id, payment.id))
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

async function remind() {
	busy.value = true
	try {
		const created = await api.dunning.create(props.companyId, props.document.id)
		reminders.value = [...reminders.value, created]
		window.open(api.dunning.pdfUrl(props.companyId, created.id), '_blank')
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

/** @param {object} sent the reminder after sending */
function onSent(sent) {
	mailing.value = null
	reminders.value = reminders.value.map((r) => (r.id === sent.id ? sent : r))
	showSuccess(t('faktura', 'E-mail sent'))
}

onMounted(load)
</script>

<style scoped>
.payments__account {
	color: var(--color-text-maxcontrast);
}

.payments {
	margin: 16px 0;
	padding: 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.payments h3 {
	margin: 0;
	font-size: 1.1em;
}

.payments__header {
	display: flex;
	align-items: center;
	gap: 12px;
	flex-wrap: wrap;
}

.payments__open,
.payments__hint {
	color: var(--color-text-maxcontrast);
}

.payments__subtitle {
	margin-top: 16px !important;
}

.payments__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 8px;
}

.payments__table td {
	padding: 4px 8px;
	border-bottom: 1px solid var(--color-border);
}

.payments__remove {
	width: 44px;
}

/* Phones: a payment wraps onto two lines instead of widening the page */
@media (max-width: 700px) {
	.payments__table tr {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		column-gap: 8px;
		border-bottom: 1px solid var(--color-border);
	}

	.payments__table td {
		padding: 4px 2px;
		border-bottom: none;
	}

	.payments__table td:empty {
		display: none;
	}

	.payments__remove {
		margin-inline-start: auto;
	}
}

.payments__form {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: end;
	margin-top: 12px;
}

.payments__form > * {
	flex: 1 1 160px;
}

.payments__method {
	flex-basis: 260px;
	margin-bottom: 0;
}

.payments__reminders {
	margin: 8px 0;
	padding: 0;
	list-style: none;
}

.payments__reminders li {
	display: flex;
	align-items: center;
	gap: 4px;
	flex-wrap: wrap;
}

.payments__reminders a {
	text-decoration: underline;
}

.num {
	text-align: end;
	font-variant-numeric: tabular-nums;
}

.badge {
	border-radius: var(--border-radius-pill);
	padding: 2px 10px;
	background-color: var(--color-background-dark);
	white-space: nowrap;
}

.badge--paid {
	background-color: var(--color-success);
	color: var(--color-success-text, white);
}

.badge--partial {
	background-color: var(--color-warning);
	color: var(--color-warning-text, black);
}
</style>
