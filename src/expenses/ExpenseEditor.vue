<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="expense-editor">
		<div class="expense-editor__header">
			<NcButton variant="tertiary" @click="$emit('close')">
				← {{ t('faktura', 'Expenses') }}
			</NcButton>
			<h2>
				{{ expense?.number ?? (isNew ? t('faktura', 'New expense') : t('faktura', 'Expense draft')) }}
				<span v-if="expense" class="badge">{{ expenseStatusLabel(expense.status) }}</span>
			</h2>
		</div>
		<NcLoadingIcon v-if="loading" :size="32" />
		<template v-else>
			<NcNoteCard v-if="message" :type="message.type" :text="message.text" />
			<NcNoteCard
				v-if="booked"
				type="info"
				:text="expense.reversesId
					? t('faktura', 'This is a reversal. Booked expenses cannot be changed.')
					: t('faktura', 'Booked expenses cannot be changed. Reverse the expense and enter it again to correct it.')" />

			<fieldset class="expense-editor__grid" :disabled="readonly">
				<NcTextField
					v-model="form.supplierName"
					:label="t('faktura', 'Supplier')"
					:error="!!errors.supplierName" />
				<NcTextField v-model="form.supplierVatId" :label="t('faktura', 'Supplier VAT ID')" />
				<NcTextField v-model="form.receiptNumber" :label="t('faktura', 'Receipt no.')" />
				<NcTextField
					v-model="form.receiptDate"
					type="date"
					:label="t('faktura', 'Receipt date')"
					:error="!!errors.receiptDate" />
				<NcTextField
					v-model="form.paidOn"
					type="date"
					:label="t('faktura', 'Paid on')"
					:error="!!errors.paidOn"
					:helperText="t('faktura', 'Decides the year of the cash-basis accounts')" />
				<NcSelect
					v-model="form.paymentMethod"
					:inputLabel="t('faktura', 'Payment method')"
					:options="paymentMethodOptions()"
					:reduce="(o) => o.value"
					:disabled="readonly" />
			</fieldset>

			<div class="expense-editor__file">
				<span>{{ t('faktura', 'Receipt file') }}:</span>
				<a v-if="fileName && !isNew" :href="api.expenses.fileUrl(companyId, expense.id)" target="_blank">{{ fileName }}</a>
				<span v-else-if="form.filePath">{{ form.filePath }}</span>
				<span v-else class="muted">{{ t('faktura', 'none') }}</span>
				<NcButton v-if="!readonly" variant="secondary" @click="chooseFile">
					{{ t('faktura', 'Choose from Files') }}
				</NcButton>
				<NcLoadingIcon v-if="scanning" :size="20" :name="t('faktura', 'Reading receipt …')" />
				<NcButton v-if="!readonly && (fileName || form.filePath)" variant="tertiary" @click="clearFile">
					{{ t('faktura', 'Remove') }}
				</NcButton>
			</div>

			<NcCheckboxRadioSwitch v-model="form.amountsAreGross" type="switch" :disabled="readonly">
				{{ t('faktura', 'Amounts include VAT (gross)') }}
			</NcCheckboxRadioSwitch>

			<div class="expense-editor__scroll">
				<table class="expense-editor__lines">
					<thead>
						<tr>
							<th>{{ t('faktura', 'Category') }}</th>
							<th>{{ t('faktura', 'Description') }}</th>
							<th>{{ form.amountsAreGross ? t('faktura', 'Gross') : t('faktura', 'Net') }}</th>
							<th>{{ t('faktura', 'VAT %') }}</th>
							<th>{{ t('faktura', 'Private %') }}</th>
							<th>{{ t('faktura', 'Input tax deductible') }}</th>
							<th class="num">
								{{ t('faktura', 'VAT') }}
							</th>
							<th />
						</tr>
					</thead>
					<tbody>
						<tr v-for="(line, i) in form.lines" :key="i">
							<td class="expense-editor__category">
								<NcSelect
									v-model="line.category"
									:inputLabel="t('faktura', 'Category')"
									:labelOutside="true"
									:options="categories"
									:reduce="(o) => o.key"
									:clearable="false"
									:disabled="readonly"
									label="text" />
							</td>
							<td>
								<NcTextField
									v-model="line.description"
									:label="t('faktura', 'Description')"
									:labelOutside="true"
									:disabled="readonly" />
							</td>
							<td class="expense-editor__amount">
								<NcTextField
									v-model="line.amount"
									:label="t('faktura', 'Amount')"
									:labelOutside="true"
									inputmode="decimal"
									:error="!!errors['lines.' + i + '.amount']"
									:disabled="readonly" />
							</td>
							<td class="expense-editor__small">
								<NcTextField
									v-model="line.vatRate"
									:label="t('faktura', 'VAT %')"
									:labelOutside="true"
									inputmode="decimal"
									:disabled="readonly" />
							</td>
							<td class="expense-editor__small">
								<NcTextField
									v-model="line.privatePercent"
									:label="t('faktura', 'Private %')"
									:labelOutside="true"
									inputmode="decimal"
									:disabled="readonly" />
							</td>
							<td>
								<NcCheckboxRadioSwitch v-model="line.deductible" :disabled="readonly || smallBusiness" />
							</td>
							<td class="num">
								{{ preview(line)?.tax ?? '–' }}
							</td>
							<td>
								<NcButton
									v-if="!readonly"
									variant="tertiary"
									:aria-label="t('faktura', 'Remove line')"
									@click="form.lines.splice(i, 1)">
									×
								</NcButton>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<div v-if="!readonly" class="expense-editor__actions">
				<NcButton variant="secondary" @click="form.lines.push(emptyExpenseLine())">
					{{ t('faktura', 'Add line') }}
				</NcButton>
				<NcButton variant="secondary" @click="trip = true">
					{{ t('faktura', 'Add business trip') }}
				</NcButton>
			</div>
			<p v-if="tripNote" class="muted">
				{{ tripNote }}
			</p>
			<TripDialog
				v-if="trip"
				:companyId="companyId"
				@close="trip = false"
				@add="addTrip" />
			<p v-if="smallBusiness" class="muted">
				{{ t('faktura', 'Small business: input tax cannot be deducted, the gross amount is the expense.') }}
			</p>

			<dl class="expense-editor__totals">
				<dt>{{ t('faktura', 'Net') }}</dt>
				<dd>{{ formatMoney(totals.net, currency) }}</dd>
				<dt>{{ t('faktura', 'VAT') }}</dt>
				<dd>{{ formatMoney(totals.tax, currency) }}</dd>
				<dt>{{ t('faktura', 'Gross') }}</dt>
				<dd>{{ formatMoney(totals.gross, currency) }}</dd>
				<template v-if="expense && !isNew">
					<dt>{{ t('faktura', 'Deductible input tax') }}</dt>
					<dd>{{ formatMoney(expense.deductibleTax, currency) }}</dd>
				</template>
			</dl>

			<NcTextArea v-model="form.note" :label="t('faktura', 'Note')" :disabled="readonly" />

			<div class="expense-editor__actions">
				<template v-if="!readonly">
					<NcButton variant="primary" :disabled="busy" @click="save()">
						{{ t('faktura', 'Save draft') }}
					</NcButton>
					<NcButton variant="secondary" :disabled="busy" @click="book">
						{{ t('faktura', 'Book') }}
					</NcButton>
					<NcButton
						v-if="!isNew"
						variant="error"
						:disabled="busy"
						@click="remove">
						{{ t('faktura', 'Delete draft') }}
					</NcButton>
				</template>
				<NcButton
					v-else-if="canEdit && booked && !expense.reversesId"
					variant="secondary"
					:disabled="busy"
					@click="reverse">
					{{ t('faktura', 'Reverse') }}
				</NcButton>
			</div>
		</template>
	</div>
</template>

<script setup>
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import TripDialog from './TripDialog.vue'
import { api } from '../api.js'
import { formatMoney, paymentMethodOptions } from '../dunning.js'
import { applyScan, e6ToDecimal, emptyExpenseLine, expenseStatusLabel, missingExpenseText, scanText, splitLine } from '../expenses.js'
import { centsToDecimal, parseE6 } from '../money.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	id: { type: [Number, String], required: true },
	viewer: { type: Boolean, default: false },
	smallBusiness: { type: Boolean, default: false },
	currency: { type: String, default: 'EUR' },
})
const emit = defineEmits(['close', 'open'])

const isNew = computed(() => props.id === 'new')
const expense = ref(null)
const fileName = ref(null)
const categories = ref([])
const loading = ref(true)
const busy = ref(false)
const errors = ref({})
const message = ref(null)
const form = ref(blankForm())
const trip = ref(false)
const tripNote = ref('')

const booked = computed(() => expense.value?.status === 'booked')
const canEdit = computed(() => !props.viewer)
const readonly = computed(() => !canEdit.value || booked.value)

/** @return {object} empty form */
function blankForm() {
	return {
		supplierName: '',
		supplierVatId: '',
		supplierCountry: '',
		receiptNumber: '',
		receiptDate: '',
		paidOn: '',
		paymentMethod: 'transfer',
		note: '',
		amountsAreGross: true,
		filePath: null,
		clearFile: false,
		lines: [emptyExpenseLine()],
	}
}

/** @param {object} line form line */
function preview(line) {
	const split = splitLine(parseE6(line.amount), parseE6(line.vatRate || '0'), form.value.amountsAreGross)
	return split ? { ...split, tax: centsToDecimal(split.tax).replace('.', ',') } : null
}

const loadedLines = ref('')
const dirtyLines = computed(() => JSON.stringify([form.value.lines, form.value.amountsAreGross]) !== loadedLines.value)

const totals = computed(() => {
	if (booked.value || (!isNew.value && expense.value && !dirtyLines.value)) {
		return { net: expense.value.netTotal, tax: expense.value.taxTotal, gross: expense.value.grossTotal }
	}
	return form.value.lines.reduce((sum, line) => {
		const split = splitLine(parseE6(line.amount), parseE6(line.vatRate || '0'), form.value.amountsAreGross)
		return split ? { net: sum.net + Number(split.net), tax: sum.tax + Number(split.tax), gross: sum.gross + Number(split.gross) } : sum
	}, { net: 0, tax: 0, gross: 0 })
})

/** @param {{expense: object, lines: Array, fileName: ?string}} data server response */
function fill(data) {
	expense.value = data.expense
	fileName.value = data.fileName
	const e = data.expense
	form.value = {
		supplierName: e.supplierName ?? '',
		supplierVatId: e.supplierVatId ?? '',
		supplierCountry: e.supplierCountry ?? '',
		receiptNumber: e.receiptNumber ?? '',
		receiptDate: e.receiptDate ?? '',
		paidOn: e.paidOn ?? '',
		paymentMethod: e.paymentMethod ?? 'transfer',
		note: e.note ?? '',
		amountsAreGross: true,
		filePath: null,
		clearFile: false,
		lines: data.lines.map((l) => ({
			category: l.category,
			description: l.description ?? '',
			amount: centsToDecimal(l.net + l.tax),
			vatRate: e6ToDecimal(l.vatRateE6),
			privatePercent: e6ToDecimal(l.privatePercentE6),
			deductible: !!l.deductible,
		})),
	}
	if (form.value.lines.length === 0) {
		form.value.lines.push(emptyExpenseLine())
	}
	loadedLines.value = JSON.stringify([form.value.lines, form.value.amountsAreGross])
}

/** @return {object} request body */
function payload() {
	const f = form.value
	const body = {
		supplierName: f.supplierName,
		supplierVatId: f.supplierVatId || null,
		supplierCountry: f.supplierCountry || null,
		receiptNumber: f.receiptNumber || null,
		receiptDate: f.receiptDate || null,
		paidOn: f.paidOn || null,
		paymentMethod: f.paymentMethod || null,
		note: f.note || null,
		amountsAreGross: f.amountsAreGross,
		lines: f.lines.filter((l) => String(l.amount).trim() !== '').map((l) => ({
			category: l.category,
			description: l.description || null,
			amount: String(l.amount).replace(',', '.'),
			vatRate: String(l.vatRate || '0').replace(',', '.'),
			privatePercent: String(l.privatePercent || '0').replace(',', '.'),
			deductible: l.deductible,
		})),
	}
	if (f.filePath) {
		body.filePath = f.filePath
	} else if (f.clearFile) {
		body.fileId = null
	}
	return body
}

/**
 * @param {boolean} quiet no success toast
 * @return {Promise<number|null>} id of the saved draft
 */
async function save(quiet = false) {
	busy.value = true
	errors.value = {}
	message.value = null
	try {
		const data = isNew.value
			? await api.expenses.create(props.companyId, payload())
			: await api.expenses.update(props.companyId, expense.value.id, payload())
		fill(data)
		if (!quiet) {
			showSuccess(t('faktura', 'Saved'))
		}
		if (isNew.value) {
			emit('open', data.expense.id)
		}
		return data.expense.id
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = { type: 'error', text: e.message }
		return null
	} finally {
		busy.value = false
	}
}

async function book() {
	const id = await save(true)
	if (id === null || !window.confirm(t('faktura', 'Book this expense? It gets a receipt number, the receipt file is copied to the archive and the expense can no longer be changed.'))) {
		return
	}
	busy.value = true
	try {
		fill(await api.expenses.book(props.companyId, id))
		showSuccess(t('faktura', 'Expense booked'))
	} catch (e) {
		message.value = { type: 'error', text: e.missing?.length ? missingExpenseText(e.missing) : e.message }
	} finally {
		busy.value = false
	}
}

async function reverse() {
	const date = window.prompt(t('faktura', 'Date of the reversal (YYYY-MM-DD)'), new Date().toISOString().slice(0, 10))
	if (date === null) {
		return
	}
	busy.value = true
	try {
		const data = await api.expenses.reverse(props.companyId, expense.value.id, date)
		showSuccess(t('faktura', 'Reversal {number} booked', { number: data.expense.number }))
		emit('open', data.expense.id)
	} catch (e) {
		showError(e.message)
	} finally {
		busy.value = false
	}
}

async function remove() {
	if (!window.confirm(t('faktura', 'Delete this draft?'))) {
		return
	}
	try {
		await api.expenses.remove(props.companyId, expense.value.id)
		emit('close')
	} catch (e) {
		showError(e.message)
	}
}

async function chooseFile() {
	try {
		const path = await getFilePickerBuilder(t('faktura', 'Choose receipt'))
			.setMultiSelect(false)
			.setMimeTypeFilter(['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'application/xml', 'text/xml'])
			.addButton({ label: t('faktura', 'Use as receipt'), variant: 'primary', callback: () => {} })
			.build()
			.pick()
		form.value.filePath = path
		form.value.clearFile = false
	} catch {
		// closed without choosing
		return
	}
	await scanReceipt(form.value.filePath)
}

const scanning = ref(false)

/** @param {object} suggestion receipt-scan suggestion */
function showScan(suggestion) {
	const linesTaken = applyScan(form.value, suggestion)
	const warn = suggestion.warnings.length > 0 || !linesTaken
	message.value = { type: warn ? 'warning' : 'info', text: scanText(suggestion, linesTaken) }
}

/**
 * Reads the chosen file: e-invoice data or text right away, OCR in the
 * background (polled for up to two minutes).
 *
 * @param {string} path file of the user
 */
async function scanReceipt(path) {
	scanning.value = true
	try {
		let result = await api.expenses.scan(props.companyId, path)
		if (result.status === 'pending') {
			message.value = { type: 'info', text: t('faktura', 'Recognising text …') }
			for (let i = 0; i < 40 && result.status === 'pending' && form.value.filePath === path; i++) {
				await new Promise((resolve) => setTimeout(resolve, 3000))
				result = { ...result, ...await api.expenses.scanResult(props.companyId, result.taskId) }
			}
			if (result.status !== 'done') {
				message.value = null
			}
		}
		if (result.status === 'done' && form.value.filePath === path) {
			showScan(result.suggestion)
		}
	} catch {
		// Reading is a convenience; the file is still attached
	} finally {
		scanning.value = false
	}
}

/** @param {{lines: Array, date: string, note: string}} result calculated trip */
function addTrip(result) {
	const f = form.value
	f.lines = f.lines.filter((l) => String(l.amount).trim() !== '')
	f.lines.push(...result.lines.map((l) => ({ ...l, privatePercent: '0' })))
	f.amountsAreGross = true
	f.supplierName ||= t('faktura', 'Own receipt: business trip')
	f.receiptDate ||= result.date
	f.paidOn ||= result.date
	tripNote.value = result.note
	trip.value = false
}

function clearFile() {
	form.value.filePath = null
	form.value.clearFile = true
	fileName.value = null
}

onMounted(async () => {
	try {
		const list = await api.expenses.categories(props.companyId)
		categories.value = list.map((c) => ({ ...c, text: c.formField ? `${c.label} (${c.formField.split(' ')[0]})` : c.label }))
		if (!isNew.value) {
			fill(await api.expenses.get(props.companyId, props.id))
		}
	} catch (e) {
		message.value = { type: 'error', text: e.message }
	} finally {
		loading.value = false
	}
})
</script>

<style scoped>
.expense-editor {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
	max-width: 1200px;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.expense-editor__header {
	display: flex;
	align-items: center;
	gap: 12px;
}

.expense-editor__header h2 {
	margin: 0;
}

.expense-editor__grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
	gap: 12px;
	border: none;
	padding: 0;
	margin: 0;
	align-items: start;
}

.expense-editor__file {
	display: flex;
	align-items: center;
	gap: 8px;
	flex-wrap: wrap;
}

.expense-editor__file a {
	text-decoration: underline;
}

.expense-editor__scroll {
	overflow-x: auto;
}

.expense-editor__lines {
	width: 100%;
	border-collapse: collapse;
}

.expense-editor__lines th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 4px;
}

.expense-editor__lines td {
	padding: 4px;
	vertical-align: middle;
}

.expense-editor__category {
	min-width: 320px;
}

.expense-editor__amount {
	min-width: 110px;
}

.expense-editor__small {
	width: 90px;
}

.expense-editor__totals {
	display: grid;
	grid-template-columns: max-content max-content;
	gap: 4px 24px;
	margin-inline-start: auto;
	font-variant-numeric: tabular-nums;
}

.expense-editor__totals dt,
.expense-editor__totals dd {
	margin: 0;
	padding: 0;
	height: auto;
}

.expense-editor__totals dd {
	text-align: end;
}

.expense-editor__actions {
	display: flex;
	gap: 8px;
}

.muted {
	color: var(--color-text-maxcontrast);
}

.num {
	text-align: end !important;
	font-variant-numeric: tabular-nums;
}

.badge {
	border-radius: var(--border-radius-pill);
	padding: 2px 10px;
	font-size: 0.8em;
	font-weight: normal;
	background-color: var(--color-background-dark);
}
</style>
