<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="expense-editor">
		<EditorBar
			:backLabel="backLabel || t('faktura', 'Expenses')"
			:title="expense?.number ?? (isNew ? t('faktura', 'New expense') : (expense?.supplierName || t('faktura', 'Expense draft')))"
			:status="status"
			:statusClass="booked && !reversedBy ? 'final' : ''"
			:saveState="readonly || loading || missing ? '' : (dirty ? 'dirty' : (isNew ? '' : 'saved'))"
			@back="$emit('close')">
			<template v-if="!readonly && !loading && !missing">
				<NcButton :disabled="busy" @click="save()">
					{{ t('faktura', 'Save draft') }}
				</NcButton>
				<NcButton variant="primary" :disabled="busy" @click="book">
					{{ t('faktura', 'Book') }}
				</NcButton>
			</template>
			<NcButton
				v-if="canEdit && payable"
				variant="primary"
				:disabled="busy"
				@click="paying = true">
				{{ t('faktura', 'Record payment') }}
			</NcButton>
			<NcButton
				v-if="readonly && canEdit && reversibleFrom && !expense?.discountOfId"
				:disabled="busy"
				@click="reverse">
				{{ t('faktura', 'Reverse') }}
			</NcButton>
			<NcActions v-if="(!readonly || canEdit) && !isNew && !loading && !missing" forceMenu>
				<NcActionButton v-if="canEdit && !expense?.fixedCostId && !expense?.reversesId" :disabled="busy" @click="toFixedCost">
					{{ t('faktura', 'Set up as fixed cost') }}
				</NcActionButton>
				<NcActionButton v-if="canEdit && unpayable" :disabled="busy" @click="unpay">
					{{ t('faktura', 'Take back the payment') }}
				</NcActionButton>
				<NcActionButton v-if="!readonly" :disabled="busy" @click="remove">
					{{ t('faktura', 'Delete draft') }}
				</NcActionButton>
			</NcActions>
		</EditorBar>

		<NcLoadingIcon v-if="loading" :size="32" class="expense-editor__loading" />
		<div v-else class="expense-editor__content">
			<NcNoteCard
				v-if="duplicate"
				type="warning"
				:text="t('faktura', 'Another expense with this supplier and receipt number exists. Please check before booking whether this receipt was entered twice.')" />
			<span v-if="conflict" ref="conflictNote" />
			<NcNoteCard v-if="conflict === 'gone'" type="warning" :text="t('faktura', 'This draft does not exist any more. It may have been deleted by someone else or in another window.')" />
			<NcNoteCard v-else-if="conflict" type="warning">
				<p>{{ t('faktura', 'This draft was changed in the meantime, by someone else or in another window. So that those changes are not overwritten, nothing is saved here any more. Loading the current version discards what was entered here since the last save.') }}</p>
				<NcButton class="expense-editor__reload" :disabled="busy" @click="loadCurrent">
					{{ t('faktura', 'Load the current version') }}
				</NcButton>
			</NcNoteCard>
			<!-- What was read from the receipt arrives by itself, it must not scroll while something is typed -->
			<NcNoteCard
				v-if="message"
				v-reveal="message.type === 'error' ? message : null"
				:type="message.type"
				:text="message.text" />
			<NcNoteCard
				v-if="expense?.fixedCostId && expense.status === 'draft' && (!expense.fileId || expense.fixedCostState !== 'missing')"
				:type="expense.fixedCostState === 'ready' ? 'info' : 'warning'"
				:text="!expense.fileId
					? t('faktura', 'Fixed cost: the receipt is missing. It is attached here when it arrives through the receipt inbox or an upload, and then booked.')
					: (expense.fixedCostState === 'review'
						? t('faktura', 'Fixed cost: something about the receipt is unclear (for example amount, date, number or VAT; the notification says what). Please check and book it.')
						: t('faktura', 'Fixed cost: the receipt is in. The expense is booked automatically on its due date.'))" />
			<NcNoteCard v-if="booked" type="info">
				<template v-if="expense.reversesId">
					{{ t('faktura', 'This is a reversal. Booked expenses cannot be changed.') }}
					<a href="#" class="expense-editor__link" @click.prevent="$emit('open', expense.reversesId)">{{ t('faktura', 'Open the reversed expense') }}</a>
				</template>
				<template v-else-if="reversedBy">
					{{ t('faktura', 'This expense has been reversed.') }}
					<a href="#" class="expense-editor__link" @click.prevent="$emit('open', reversedBy.id)">{{ t('faktura', 'Open reversal {number}', { number: reversedBy.number }) }}</a>
				</template>
				<template v-else-if="expense.discountOfId">
					{{ t('faktura', 'This is the cash discount of another expense. To correct it, take back the payment of that expense.') }}
					<a href="#" class="expense-editor__link" @click.prevent="$emit('open', expense.discountOfId)">{{ t('faktura', 'Open the expense') }}</a>
				</template>
				<template v-else-if="payable">
					{{ unpaidText }}
					{{ parts.length
						? t('faktura', 'Each payment counts in the cash-basis summary on its day.')
						: t('faktura', 'It counts in the cash-basis summary once the payment is recorded.') }}
				</template>
				<template v-else>
					{{ t('faktura', 'Booked expenses cannot be changed. Reverse the expense and enter it again to correct it.') }}
				</template>
			</NcNoteCard>

			<NcNoteCard v-if="discount" type="info">
				{{ t('faktura', 'Paid less {amount} cash discount.', { amount: formatMoney(discount.amount, currency) }) }}
				<a href="#" class="expense-editor__link" @click.prevent="$emit('open', discount.id)">{{ t('faktura', 'Open the cash discount {number}', { number: discount.number }) }}</a>
			</NcNoteCard>

			<NcNoteCard v-if="parts.length" type="info">
				<p>{{ payable ? t('faktura', 'Paid in part, {amount} still to pay.', { amount: formatMoney(open, currency) }) : t('faktura', 'Paid in parts:') }}</p>
				<ul>
					<li v-for="p in parts" :key="p.id">
						{{ formatDate(p.paidOn) }} · {{ formatMoney(p.amount, currency) }} · {{ paymentMethodLabel(p.method) }}
					</li>
					<li v-if="!payable">
						{{ formatDate(expense.paidOn) }} · {{ formatMoney(open, currency) }} · {{ paymentMethodLabel(expense.paymentMethod) }}
					</li>
				</ul>
			</NcNoteCard>

			<section v-if="turnOfYear" class="sidecard expense-editor__turn">
				<h3>{{ t('faktura', 'Paid around the turn of the year') }}</h3>
				<p>{{ turnOfYearText(turnOfYear) }}</p>
				<p v-if="turnOfYear.due">
					{{ t('faktura', 'Due on {date}', { date: formatDate(turnOfYear.due) }) }}
				</p>
				<YearChoice
					:companyId="companyId"
					:expenseId="expense.id"
					:choice="turnOfYear"
					:disabled="!canEdit"
					@saved="fill" />
			</section>

			<NcNoteCard v-for="line in assetLines" :key="line.expenseLineId" type="warning">
				{{ t('faktura', '{name} ({amount}) is not in the asset register and counts in full at once. Purchases above the limit for low-value assets are written off over their useful life.', { name: line.description || line.supplierName, amount: formatMoney(line.cost, currency) }) }}
				<NcButton v-if="canEdit" class="expense-editor__asset" @click="$emit('asset', line.expenseLineId)">
					{{ t('faktura', 'Take over into the asset register') }}
				</NcButton>
			</NcNoteCard>

			<!-- Not to be changed while it is being saved: the answer replaces the form -->
			<div v-if="!missing" class="expense" :inert="saving || null">
				<section class="receipt" :aria-label="t('faktura', 'Receipt file')">
					<iframe
						v-if="previewKind === 'pdf'"
						:src="previewUrl + '#view=FitH&navpanes=0&toolbar=0'"
						:title="fileName"
						class="receipt__frame" />
					<img
						v-else-if="previewKind === 'image'"
						:src="previewUrl"
						:alt="fileName ?? form.filePath"
						class="receipt__image">
					<div v-else class="receipt__empty">
						<NcIconSvgWrapper :path="mdiReceiptTextOutline" :size="48" />
						<p v-if="form.filePath || fileName">
							{{ form.filePath ?? fileName }}
						</p>
						<p v-else class="muted">
							{{ t('faktura', 'No receipt file yet. E-invoices and PDFs are read automatically.') }}
						</p>
					</div>
					<div class="receipt__bar">
						<a
							v-if="fileName && !isNew && !form.filePath"
							:href="api.expenses.fileUrl(companyId, expense.id)"
							target="_blank"
							class="receipt__name">{{ fileName }}</a>
						<span v-else-if="form.filePath" class="receipt__name">{{ form.filePath }}</span>
						<NcLoadingIcon v-if="scanning" :size="20" :name="t('faktura', 'Reading receipt …')" />
						<span class="receipt__spacer" />
						<NcButton v-if="!readonly" size="small" @click="chooseFile">
							{{ fileName || form.filePath ? t('faktura', 'Replace') : t('faktura', 'Choose from Files') }}
						</NcButton>
						<NcButton
							v-if="!readonly && (fileName || form.filePath)"
							size="small"
							variant="tertiary"
							@click="clearFile">
							{{ t('faktura', 'Remove') }}
						</NcButton>
					</div>
				</section>

				<div class="expense__form">
					<fieldset class="expense__grid sidecard" :disabled="readonly">
						<NcTextField
							v-model="form.supplierName"
							class="expense__wide"
							:class="{ scanned: scanned.has('supplierName') }"
							:label="t('faktura', 'Supplier')"
							:error="!!errors.supplierName" />
						<NcTextField v-model="form.receiptNumber" :class="{ scanned: scanned.has('receiptNumber') }" :label="t('faktura', 'Receipt no.')" />
						<NcTextField v-model="form.supplierVatId" :class="{ scanned: scanned.has('supplierVatId') }" :label="t('faktura', 'Supplier VAT ID')" />
						<NcTextField
							v-model="form.receiptDate"
							type="date"
							:class="{ scanned: scanned.has('receiptDate') }"
							:label="t('faktura', 'Receipt date')"
							:error="!!errors.receiptDate" />
						<NcTextField
							v-model="form.paidOn"
							type="date"
							:label="t('faktura', 'Paid on')"
							:error="!!errors.paidOn"
							:helperText="form.paidOn ? t('faktura', 'Decides the year of the cash-basis accounts') : t('faktura', 'Leave empty if it is not paid yet')" />
						<NcTextField
							v-if="!form.paidOn || form.dueOn"
							v-model="form.dueOn"
							type="date"
							:label="t('faktura', 'To be paid by')"
							:error="!!errors.dueOn" />
						<NcSelect
							v-if="form.paidOn"
							v-model="form.paymentMethod"
							class="expense__wide"
							:inputLabel="t('faktura', 'Payment method')"
							:options="methodOptions"
							:reduce="(o) => o.value"
							:disabled="readonly" />
						<NcSelect
							class="expense__wide"
							:class="{ scanned: scanned.has('vatCase') }"
							:modelValue="form.vatCase ?? 'none'"
							:inputLabel="t('faktura', 'VAT')"
							:options="vatCases"
							:reduce="(o) => o.value"
							:clearable="false"
							:disabled="readonly"
							@update:modelValue="(value) => setVatCase(form, value, options)" />
						<p v-if="form.vatCase && !readonly" class="expense__wide muted">
							{{ vatCaseText(form.vatCase, smallBusiness, country) }}
						</p>
						<NcTextField
							v-if="hasImportVat && !form.vatCase"
							v-model="form.serviceOn"
							class="expense__wide"
							type="date"
							:label="country === 'DE' ? t('faktura', 'Import VAT arose on') : t('faktura', 'Date of the import VAT')"
							:error="!!errors.serviceOn"
							:helperText="country === 'DE'
								? t('faktura', 'Decides the month of the VAT return. The day is on the customs notice. Leave empty if it is the receipt date')
								: t('faktura', 'Decides the month of the VAT return: the day the customs office got the money, or the day of the import if it was booked to the account at the tax office. Leave empty if it is the receipt date')" />
						<NcTextField
							v-if="form.vatCase"
							v-model="form.serviceOn"
							class="expense__wide"
							type="date"
							:label="form.vatCase === 'goods_eu' ? t('faktura', 'Goods received on') : t('faktura', 'Date of the service or delivery')"
							:error="!!errors.serviceOn"
							:helperText="form.vatCase === 'goods_eu'
								? t('faktura', 'Can decide the month of the VAT return. Leave empty if it is the receipt date')
								: t('faktura', 'Can decide the month of the VAT return; for a period, its last day. Leave empty if it is the receipt date')" />
					</fieldset>
					<NcNoteCard v-if="!readonly && mayOweVat(form, country)" type="info">
						{{ t('faktura', 'The supplier is abroad and charges no VAT. In most cases your company then owes the VAT itself (reverse charge). If so, please choose the case under “VAT” above.') }}
						{{ t('faktura', 'Goods from outside the EU are different: their import VAT is on the receipt of the customs office or the forwarder, please enter it there.') }}
					</NcNoteCard>
					<NcNoteCard v-else-if="!readonly && mayOweDomesticVat(form, country)" type="info">
						{{ t('faktura', 'The subcontractor charges no VAT. Either it is a small business, then nothing has to be changed, or your company owes the VAT itself, for example for construction work. The invoice says so (“reverse charge” or “transfer of the tax liability”). If so, please choose the case under “VAT” above.') }}
					</NcNoteCard>

					<section class="sidecard">
						<div class="expense__lineshead">
							<h3>{{ t('faktura', 'Split') }}</h3>
							<NcCheckboxRadioSwitch
								v-if="!form.vatCase"
								v-model="form.amountsAreGross"
								type="switch"
								:disabled="readonly">
								{{ t('faktura', 'Amounts include VAT (gross)') }}
							</NcCheckboxRadioSwitch>
						</div>
						<div
							v-for="(line, i) in form.lines"
							:key="i"
							class="eline"
							:class="{ scanned: scannedLines }">
							<CategorySelect
								:modelValue="line.category"
								class="eline__category"
								:options="categories"
								:disabled="readonly"
								@update:modelValue="(key) => setCategory(line, key, categories)" />
							<NcTextField
								v-model="line.description"
								class="eline__description"
								:label="t('faktura', 'Description')"
								:disabled="readonly" />
							<VehicleSelect
								v-if="offersVehicle(line) && !(readonly && !line.vehicle)"
								:key="companyId"
								v-model="line.vehicle"
								class="eline__vehicle"
								:companyId="companyId"
								:wanted="wantsVehicle(line.category)"
								:disabled="readonly"
								:error="errors['lines.' + i + '.vehicle'] ?? ''"
								@busy="(value) => { busy = value }" />
							<AmountField
								v-model="line.amount"
								class="eline__amount"
								:label="line.importVat ? t('faktura', 'Import VAT') : form.vatCase ? t('faktura', 'Amount') : (form.amountsAreGross ? t('faktura', 'Gross') : t('faktura', 'Net'))"
								:currency="currency"
								:error="errors['lines.' + i + '.amount'] ?? ''"
								:disabled="readonly"
								@update:modelValue="delete errors['lines.' + i + '.amount']" />
							<NcTextField
								v-if="!line.importVat"
								v-model="line.vatRate"
								class="eline__small"
								:label="t('faktura', 'VAT %')"
								inputmode="decimal"
								:error="!!errors['lines.' + i + '.vatRate']"
								:disabled="readonly" />
							<NcTextField
								v-model="line.privatePercent"
								class="eline__small"
								:label="t('faktura', 'Private %')"
								inputmode="decimal"
								:error="!!errors['lines.' + i + '.privatePercent']"
								:disabled="readonly" />
							<NcCheckboxRadioSwitch v-model="line.deductible" class="eline__deductible" :disabled="readonly || smallBusiness">
								{{ t('faktura', 'Input tax deductible') }}
							</NcCheckboxRadioSwitch>
							<NcSelect
								v-if="line.importVat && country === 'AT'"
								v-model="line.importVat"
								class="eline__vehicle"
								:inputLabel="t('faktura', 'How it was paid')"
								:options="importVatOptions(country)"
								:reduce="(o) => o.value"
								:clearable="false"
								:disabled="readonly" />
							<p v-if="line.importVat && !readonly" class="eline__note">
								{{ smallBusiness
									? t('faktura', 'As a small business you cannot deduct import VAT, it is part of the expense. Customs duty and fees go on lines of their own.')
									: t('faktura', 'Only the import VAT itself is input tax. Customs duty and fees go on lines of their own.') }}
								{{ line.importVat === 'account' ? t('faktura', 'You pay it to the tax office together with the other taxes, separately from the VAT return.') : '' }}
							</p>
							<p v-if="!readonly && !line.importVat && (line.deductible || smallBusiness) && isForeignRate(line.vatRate, options)" class="eline__note">
								{{ form.vatCase ? t('faktura', 'VAT you owe yourself has a rate of your own country.') : t('faktura', '{rate} % is not a usual VAT rate in the country of your company. Please check it. It can be right on a receipt from another country, but foreign VAT is not deductible as input tax here.', { rate: line.vatRate }) }}
							</p>
							<p v-if="!readonly && !smallBusiness && noInputTaxLaw(categories, line)" class="eline__note">
								{{ noInputTaxText(noInputTaxLaw(categories, line)) }}
							</p>
							<p v-if="limitedShare(line)" class="eline__note">
								{{ limitedShare(line).deductiblePercent === 0 ? t('faktura', 'Does not count as expense in the cash-basis summary ({law}).', { law: limitedShare(line).law }) : t('faktura', 'Only {percent} % of this count as expense in the cash-basis summary ({law}); the input tax stays deductible. Faktura applies this automatically, do not enter it as private share.', { percent: limitedShare(line).deductiblePercent, law: limitedShare(line).law }) }}
							</p>
							<span class="eline__tax num">
								{{ form.vatCase ? t('faktura', 'VAT owed by you') : t('faktura', 'VAT') }} {{ preview(line)?.tax ?? '–' }}
							</span>
							<NcButton
								v-if="!readonly && form.lines.length > 1"
								class="eline__remove"
								variant="tertiary"
								size="small"
								:aria-label="t('faktura', 'Remove line')"
								@click="form.lines.splice(i, 1)">
								<template #icon>
									<NcIconSvgWrapper :path="mdiClose" :size="18" />
								</template>
							</NcButton>
						</div>
						<p v-if="!readonly && positions?.problem" class="muted">
							{{ positionsProblemText(positions.problem) }}
						</p>
						<div v-if="!readonly" class="expense__actions">
							<NcButton v-if="canSplit(form, positions)" @click="splitPositions(form, positions)">
								<template #icon>
									<NcIconSvgWrapper :path="mdiCallSplit" />
								</template>
								{{ t('faktura', 'Split into single positions') }}
							</NcButton>
							<NcButton @click="form.lines.push(emptyExpenseLine(usualVatRate(options)))">
								<template #icon>
									<NcIconSvgWrapper :path="mdiPlus" />
								</template>
								{{ t('faktura', 'Line') }}
							</NcButton>
							<NcButton v-if="!form.vatCase" variant="tertiary" @click="form.lines.push(importVatLine(form.lines))">
								{{ t('faktura', 'Add import VAT') }}
							</NcButton>
							<NcButton v-if="!form.vatCase" variant="tertiary" @click="trip = true">
								{{ t('faktura', 'Add business trip') }}
							</NcButton>
						</div>
						<p v-if="tripNote" class="muted">
							{{ tripNote }}
						</p>
					</section>

					<section class="sidecard totals">
						<div><span>{{ t('faktura', 'Net') }}</span><span>{{ formatMoney(totals.net, currency) }}</span></div>
						<div><span>{{ t('faktura', 'VAT') }}</span><span>{{ formatMoney(totals.tax, currency) }}</span></div>
						<div class="totals__gross">
							<span>{{ t('faktura', 'Gross') }}</span><span>{{ formatMoney(totals.gross, currency) }}</span>
						</div>
						<div v-if="form.vatCase">
							<span>{{ t('faktura', 'VAT owed to the tax office') }}</span><span>{{ formatMoney(totals.owed, currency) }}</span>
						</div>
						<div v-if="expense && !isNew" class="muted">
							<span>{{ t('faktura', 'Deductible input tax') }}</span><span>{{ formatMoney(expense.deductibleTax + (expense.owedDeductible ?? 0), currency) }}</span>
						</div>
						<p v-if="smallBusiness && form.vatCase" class="muted">
							{{ country === 'AT'
								? t('faktura', 'Small business: this VAT cannot be deducted. It is an expense once you have paid it to the tax office: please record the payment on the page “VAT return”.')
								: t('faktura', 'Small business: this VAT cannot be deducted. Please record its payment to the tax office on the page “VAT return”, so that it counts as an expense.') }}
						</p>
						<p v-else-if="smallBusiness" class="muted">
							{{ t('faktura', 'Small business: input tax cannot be deducted, the gross amount is the expense.') }}
						</p>
					</section>

					<NcTextArea v-model="form.note" :label="t('faktura', 'Note')" :disabled="readonly" />
				</div>
			</div>
			<ConfirmDialog
				v-if="confirm"
				:name="{ book: t('faktura', 'Book expense?'), reverse: t('faktura', 'Reverse expense?'), delete: t('faktura', 'Delete this draft?') }[confirm.kind]"
				:input="[confirm.date, confirm.reason]"
				:busy="busy"
				:buttons="[
					{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { confirm = null } },
					confirm.kind === 'book'
						? { label: t('faktura', 'Book'), variant: 'primary', callback: doBook }
						: confirm.kind === 'reverse'
							? { label: t('faktura', 'Reverse'), variant: 'primary', disabled: busy, callback: doReverse }
							: { label: t('faktura', 'Delete'), variant: 'error', callback: doRemove },
				]"
				@update:open="(open) => { if (!open) confirm = null }">
				<template v-if="confirm.kind === 'book'">
					<NcNoteCard
						v-for="note in expenseDateNotes(form, cashBookStart)"
						:key="note"
						type="warning"
						:text="note" />
					<NcNoteCard v-if="!form.paidOn" type="info" :text="t('faktura', 'There is no payment date, so the expense is booked as not paid yet. The payment is recorded later, here or in the bank view.')" />
					<ul class="fk-dialog__facts">
						<li>{{ t('faktura', 'The expense gets the next receipt number.') }}</li>
						<li>{{ t('faktura', 'The receipt file is copied to the archive.') }}</li>
						<li>{{ t('faktura', 'It can no longer be changed afterwards.') }}</li>
					</ul>
				</template>
				<template v-else-if="confirm.kind === 'reverse'">
					<p>{{ t('faktura', 'A reversal is booked on this date. The original stays unchanged.') }}</p>
					<NcTextField
						v-model="confirm.date"
						type="date"
						:min="reversibleFrom"
						:max="localToday()"
						:label="t('faktura', 'Date of the reversal')"
						:error="!!confirm.errors.date"
						:helperText="confirm.errors.date ? t('faktura', confirm.errors.date) : ''" />
					<NcTextField
						v-model="confirm.reason"
						:label="t('faktura', 'Reason')"
						maxlength="255"
						:error="!!confirm.errors.reason"
						:helperText="confirm.errors.reason ? t('faktura', confirm.errors.reason) : ''" />
					<NcNoteCard v-if="reversalWarning" type="warning" :text="reversalWarning" />
					<NcNoteCard
						v-if="confirm.message"
						v-reveal="confirm.message"
						type="error"
						:text="confirm.message" />
				</template>
			</ConfirmDialog>
			<PayDialog
				v-if="paying"
				:companyId="companyId"
				:expense="expense"
				:unpaid="open"
				:currency="currency"
				@close="paying = false"
				@saved="onPaid" />
			<TripDialog
				v-if="trip"
				:companyId="companyId"
				@close="trip = false"
				@add="addTrip" />
		</div>
	</div>
</template>

<script>
/**
 * Id of a new expense that was saved by "Book": saving opens it in a new
 * editor instance, which then asks for the confirmation.
 */
let bookAfterOpen = null
</script>

<script setup>
import { mdiCallSplit, mdiClose, mdiPlus, mdiReceiptTextOutline } from '@mdi/js'
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import CategorySelect from '../components/CategorySelect.vue'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import EditorBar from '../components/EditorBar.vue'
import VehicleSelect from '../components/VehicleSelect.vue'
import PayDialog from './PayDialog.vue'
import TripDialog from './TripDialog.vue'
import YearChoice from './YearChoice.vue'
import { answerLost, api, draftSaver, errorText, hasFieldErrors } from '../api.js'
import { periodWarning } from '../cashbook/cashBook.js'
import { confirmAction } from '../confirm.js'
import { expenseDateNotes, formatDate, localToday } from '../documents.js'
import { formatMoney, paymentMethodLabel, paymentMethodOptions } from '../dunning.js'
import { amountErrors, applyScan, canSplit, e6ToDecimal, emptyExpenseLine, expenseStatusLabel, importVatLine, importVatOptions, isForeignRate, keptTax, lineParts, mayOweDomesticVat, mayOweVat, missingExpenseText, noInputTaxLaw, noInputTaxText, positionsProblemText, scanText, setCategory, setVatCase, splitPositions, statedTax, turnOfYearText, usualVatRate, vatCaseOptions, vatCaseText } from '../expenses.js'
import { fixedCostFromExpense, setPrefill } from '../fixedCosts.js'
import { formatDecimal, inputDecimal } from '../format.js'
import { centsToDecimal, parseAmount, sendDecimal } from '../money.js'
import { vReveal } from '../reveal.js'
import { currentCompany, setLeaveGuard } from '../store.js'
import { offersVehicle, wantsVehicle } from '../vehicles.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	id: { type: [Number, String], required: true },
	viewer: { type: Boolean, default: false },
	smallBusiness: { type: Boolean, default: false },
	currency: { type: String, default: 'EUR' },
	/** VAT rates of the company's country */
	options: { type: Object, default: () => ({}) },
	/** where the back button leads to, if not to the list */
	backLabel: { type: String, default: '' },
})
const emit = defineEmits(['close', 'open', 'asset', 'fixedCost'])

const isNew = computed(() => props.id === 'new')
const expense = ref(null)
/** An expense that could not be loaded: an empty form would be saved over it */
const missing = computed(() => !isNew.value && !expense.value)
const serverLines = ref([])
const fileName = ref(null)
const categories = ref([])

/**
 * Category of the line when it is not or only partly deductible
 *
 * @param {object} line expense line
 */
function limitedShare(line) {
	const category = categories.value.find((c) => c.key === line.category)
	return typeof category?.deductiblePercent === 'number' ? category : null
}
const loading = ref(true)
const busy = ref(false)
const saving = ref(false)
const errors = ref({})
const message = ref(null)
const form = ref(blankForm())
const trip = ref(false)
const tripNote = ref('')

const hasImportVat = computed(() => form.value.lines.some((l) => l.importVat))
const booked = computed(() => expense.value?.status === 'booked')
const canEdit = computed(() => !props.viewer)
const country = computed(() => currentCompany.value?.countryCode ?? '')
const vatCases = computed(() => vatCaseOptions(country.value))
const readonly = computed(() => !canEdit.value || booked.value)
/** header fields and lines filled in from the last receipt scan, highlighted until saved */
const scanned = ref(new Set())
const scannedLines = ref(false)
const savedJson = ref('')
const dirty = computed(() => !loading.value && !readonly.value && JSON.stringify(payload()) !== savedJson.value)

/** What the receipt pane can show: the stored file, or an image just picked from Files */
const previewKind = computed(() => {
	const name = (form.value.filePath ?? fileName.value ?? '').toLowerCase()
	if (form.value.filePath) {
		return /\.(png|jpe?g|webp)$/.test(name) ? 'image' : null
	}
	if (!fileName.value || isNew.value) {
		return null
	}
	return name.endsWith('.pdf') ? 'pdf' : (/\.(png|jpe?g|webp)$/.test(name) ? 'image' : null)
})
const previewUrl = computed(() => (form.value.filePath
	? generateUrl('/core/preview.png?file={file}&x=800&y=1100&a=1', { file: form.value.filePath })
	: api.expenses.fileUrl(props.companyId, expense.value?.id)))

/** @return {object} empty form */
function blankForm() {
	return {
		supplierName: '',
		supplierVatId: '',
		supplierCountry: '',
		receiptNumber: '',
		receiptDate: '',
		paidOn: '',
		dueOn: '',
		paymentMethod: 'transfer',
		note: '',
		amountsAreGross: true,
		vatCase: null,
		serviceOn: '',
		filePath: null,
		clearFile: false,
		lines: [emptyExpenseLine(usualVatRate(props.options))],
	}
}

/** @param {object} line form line */
function preview(line) {
	const parts = lineParts(line, form.value)
	return parts ? { ...parts, tax: formatDecimal(centsToDecimal(parts.tax)) } : null
}

/** entry of the cash book made from this expense: { number, date, closed } */
const cashEntry = ref(null)
/** its reversal: { id, number } */
const reversedBy = ref(null)
/** first day a reversal may have, null if it cannot be reversed */
const reversibleFrom = ref(null)
/** years to choose from for a payment around the turn of the year, null if there is no choice */
const turnOfYear = ref(null)
/** booked and not paid yet */
const payable = ref(false)
const unpaidText = computed(() => {
	const { dueOn } = expense.value
	if (parts.value.length) {
		return dueOn
			? t('faktura', 'Booked, but not paid in full yet. Due on {date}.', { date: formatDate(dueOn) })
			: t('faktura', 'Booked, but not paid in full yet.')
	}
	return dueOn
		? t('faktura', 'Booked, but not paid yet. Due on {date}.', { date: formatDate(dueOn) })
		: t('faktura', 'Booked, but not paid yet.')
})
/** whether the payment was added later and can be taken back */
const unpayable = ref(false)
/** cash discount taken with the payment: { id, number, amount } */
const discount = ref(null)
/** payments that left something open: { id, paidOn, method, amount } */
const parts = ref([])
/** cents still to pay, or what the last payment was over */
const open = ref(0)
const paying = ref(false)
/** The methods to choose from, and the one of a cash discount or an unpaid expense that was reversed */
const methodOptions = computed(() => {
	const { paymentMethod } = form.value
	const options = paymentMethodOptions()
	return !paymentMethod || options.some((o) => o.value === paymentMethod) ? options : [...options, { value: paymentMethod, label: paymentMethodLabel(paymentMethod) }]
})
const status = computed(() => {
	if (!expense.value) {
		return ''
	}
	return expense.value.reversesId ? t('faktura', 'Reversal') : (reversedBy.value ? t('faktura', 'Reversed') : (payable.value ? (parts.value.length ? t('faktura', 'Partly paid') : t('faktura', 'Unpaid')) : expenseStatusLabel(expense.value.status)))
})
const reversalWarning = computed(() => periodWarning({ type: 'expense', date: (expense.value?.paidOn ?? '').slice(0, 10), taxDate: expense.value?.receiptDate?.slice(0, 10) }, confirm.value?.date ?? ''))

/** first day of the cash book, null if none is kept */
const cashBookStart = ref(null)
/** state of the draft as read, see api.expenses.update */
let revision
const update = draftSaver((data) => api.expenses.update(props.companyId, expense.value.id, data))

/** 'changed' or 'gone' when somebody else did something with the draft: saving again would overwrite that */
const conflict = ref('')
const conflictNote = ref(null)

/** @param {Error} e API error */
function isConflict(e) {
	if (e.status === 404) {
		conflict.value = 'gone'
	} else if (e.status === 409 && ['changed', 'booked'].includes(e.code)) {
		conflict.value = 'changed'
	} else {
		return false
	}
	message.value = null
	showConflict()
	return true
}

/** The note is at the top, the user may be far below */
async function showConflict() {
	await nextTick()
	conflictNote.value?.scrollIntoView?.({ block: 'center' })
}

async function loadCurrent() {
	busy.value = true
	try {
		fill(await api.expenses.get(props.companyId, expense.value.id))
		message.value = null
		errors.value = {}
	} catch (e) {
		if (!isConflict(e)) {
			message.value = { type: 'error', text: errorText(e) }
		}
	} finally {
		busy.value = false
	}
}

/** the server found another expense with the same receipt number */
const duplicate = ref(false)
const loadedLines = ref('')
const dirtyLines = computed(() => JSON.stringify([form.value.lines, form.value.amountsAreGross, form.value.vatCase]) !== loadedLines.value)

const totals = computed(() => {
	if (booked.value || (!isNew.value && expense.value && !dirtyLines.value)) {
		return { net: expense.value.netTotal, tax: expense.value.taxTotal, gross: expense.value.grossTotal, owed: expense.value.owedTax ?? 0 }
	}
	return form.value.lines.reduce((sum, line) => {
		const parts = lineParts(line, form.value)
		if (!parts) {
			return sum
		}
		const [net, tax] = [Number(parts.net), Number(parts.tax)]
		return form.value.vatCase
			? { ...sum, net: sum.net + net, gross: sum.gross + net, owed: sum.owed + tax }
			: { ...sum, net: sum.net + net, tax: sum.tax + tax, gross: sum.gross + Number(parts.gross) }
	}, { net: 0, tax: 0, gross: 0, owed: 0 })
})

/**
 * @param {object} line stored line, with its gross amount
 * @param {number} tax cents
 */
function withStatedTax(line, tax) {
	return { ...line, stated: line.importVat || expense.value.vatCase ? null : statedTax(line, tax, true) }
}

/** @param {{expense: object, lines: Array, fileName: ?string}} data server response */
function fill(data) {
	expense.value = data.expense
	serverLines.value = data.lines ?? []
	fileName.value = data.fileName
	duplicate.value = !!data.duplicate
	cashEntry.value = data.cashEntry ?? null
	reversedBy.value = data.reversedBy ?? null
	reversibleFrom.value = data.reversibleFrom ?? null
	cashBookStart.value = data.cashBookStart ?? null
	turnOfYear.value = data.turnOfYear ?? null
	payable.value = !!data.payable
	unpayable.value = !!data.unpayable
	discount.value = data.discount ?? null
	parts.value = data.parts ?? []
	open.value = data.open ?? data.expense.grossTotal
	revision = data.revision
	conflict.value = ''
	const e = data.expense
	form.value = {
		supplierName: e.supplierName ?? '',
		supplierVatId: e.supplierVatId ?? '',
		supplierCountry: e.supplierCountry ?? '',
		receiptNumber: e.receiptNumber ?? '',
		receiptDate: e.receiptDate ?? '',
		paidOn: e.paidOn ?? '',
		dueOn: e.dueOn ?? '',
		paymentMethod: e.paymentMethod ?? 'transfer',
		note: e.note ?? '',
		amountsAreGross: true,
		vatCase: e.vatCase ?? null,
		serviceOn: e.serviceOn ?? '',
		filePath: null,
		clearFile: false,
		lines: data.lines.map((l) => withStatedTax({
			category: l.category,
			description: l.description ?? '',
			amount: inputDecimal(centsToDecimal(l.net + l.tax)),
			vatRate: inputDecimal(e6ToDecimal(l.vatRateE6)),
			privatePercent: inputDecimal(e6ToDecimal(l.privatePercentE6)),
			deductible: !!l.deductible,
			vehicle: l.vehicle ?? null,
			importVat: l.importVat ?? null,
		}, l.tax)),
	}
	if (form.value.lines.length === 0) {
		form.value.lines.push(emptyExpenseLine(usualVatRate(props.options)))
	}
	loadedLines.value = JSON.stringify([form.value.lines, form.value.amountsAreGross, form.value.vatCase])
	savedJson.value = JSON.stringify(payload())
	scanned.value = new Set()
	scannedLines.value = false
}

/**
 * A line without any input; it is not saved
 *
 * @param {object} line form line
 */
function isBlankLine(line) {
	return !String(line.amount ?? '').trim() && !line.description?.trim() && !line.vehicle && (line.category ?? 'other') === 'other'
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
		dueOn: f.dueOn || null,
		paymentMethod: f.paymentMethod || null,
		note: f.note || null,
		amountsAreGross: f.amountsAreGross && !f.vatCase,
		vatCase: f.vatCase,
		serviceOn: ((f.vatCase || hasImportVat.value) && f.serviceOn) || null,
		lines: f.lines.filter((l) => !isBlankLine(l)).map((l) => ({
			category: l.category,
			description: l.description || null,
			amount: parseAmount(l.amount) ?? String(l.amount),
			vatRate: sendDecimal(l.vatRate || '0'),
			privatePercent: sendDecimal(l.privatePercent || '0'),
			deductible: l.deductible,
			vehicle: l.vehicle || null,
			importVat: l.importVat || null,
			...(keptTax(l, f) === null ? {} : { tax: centsToDecimal(keptTax(l, f)) }),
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
 * @param {boolean} thenBook ask for booking once the new draft is open
 * @return {Promise<number|null>} id of the saved draft
 */
async function save(quiet = false, thenBook = false) {
	if (conflict.value) {
		showConflict()
		return null
	}
	const { companyId } = props
	const { lines } = form.value
	message.value = null
	errors.value = amountErrors(lines)
	lines.forEach((l, i) => {
		if (!isBlankLine(l) && !String(l.amount ?? '').trim()) {
			errors.value['lines.' + i + '.amount'] = 'Required'
		}
	})
	if (Object.keys(errors.value).length > 0) {
		message.value = { type: 'error', text: t('faktura', 'Please check the highlighted fields.') }
		return null
	}
	busy.value = true
	saving.value = true
	inFlight = new Promise((resolve) => {
		saveEnded = resolve
	})
	// Blank lines are not sent, so the server counts differently
	const sent = lines.flatMap((l, i) => (isBlankLine(l) ? [] : [i]))
	try {
		// Also with the address of a new expense it may have been saved already
		const data = expense.value?.id
			? await update(payload(), revision)
			: await api.expenses.create(props.companyId, payload())
		fill(data)
		if (!quiet) {
			showSuccess(t('faktura', 'Saved'))
		}
		if (companyId !== props.companyId) {
			// Another company was chosen meanwhile, the expense is in the list of the old one
			emit('close')
			return null
		}
		if (isNew.value && !leaving) {
			bookAfterOpen = thenBook ? data.expense.id : null
			emit('open', data.expense.id)
		}
		return data.expense.id
	} catch (e) {
		if (answerLost(e)) {
			// It may be stored: also going back to the text before has to be saved
			savedJson.value = ''
		}
		if (expense.value?.id && isConflict(e)) {
			return null
		}
		errors.value = Object.fromEntries(Object.entries(e.fields ?? {}).map(([field, text]) => [field.replace(/^lines\.(\d+)/, (_, i) => 'lines.' + (sent[i] ?? i)), text]))
		message.value = { type: 'error', text: errorText(e) }
		return null
	} finally {
		busy.value = false
		saving.value = false
		saveEnded?.()
	}
}

/** Open confirmation: { kind: 'book' | 'reverse' | 'delete', date } */
const confirm = ref(null)

/** Saves, then asks before booking */
async function book() {
	const wasNew = isNew.value
	const id = await save(true, true)
	if (id !== null && !wasNew) {
		confirm.value = { kind: 'book' }
	}
}

async function doBook() {
	confirm.value = null
	busy.value = true
	try {
		fill(await api.expenses.book(props.companyId, expense.value.id, revision, !form.value.paidOn))
		if (props.smallBusiness && expense.value.owedTax && currentCompany.value) {
			// The server has shown the page, which small businesses do not need otherwise
			currentCompany.value.showVatReturn = true
		}
		showSuccess(cashEntry.value
			? t('faktura', 'Expense booked and entered in the cash book as {number}', { number: cashEntry.value.number })
			: t('faktura', 'Expense booked'))
	} catch (e) {
		if (isConflict(e)) {
			return
		}
		message.value = { type: 'error', text: e.missing?.length ? missingExpenseText(e.missing) : errorText(e) }
	} finally {
		busy.value = false
	}
}

/** @param {object} data the paid expense */
function onPaid(data) {
	paying.value = false
	fill(data)
	showSuccess(t('faktura', 'Payment recorded'))
}

async function unpay() {
	if (!await confirmAction({
		title: t('faktura', 'Take back the payment?'),
		lines: [
			parts.value.length
				? t('faktura', 'Only the last payment is taken back. What it paid is open again.')
				: t('faktura', 'The expense is unpaid again and does not count in the cash-basis summary until a payment is recorded.'),
			...(discount.value ? [t('faktura', 'The cash discount is reversed.')] : []),
		],
		action: t('faktura', 'Take back the payment'),
	})) {
		return
	}
	busy.value = true
	try {
		fill(await api.expenses.unpay(props.companyId, expense.value.id))
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

function reverse() {
	// In the cash book a mistake is taken back on its own day, as long as the month is open
	const entry = cashEntry.value
	confirm.value = { kind: 'reverse', date: entry && !entry.closed ? reversibleFrom.value : localToday(), reason: '', errors: {}, message: '' }
}

async function doReverse() {
	if (busy.value) {
		return false
	}
	const open = confirm.value
	Object.assign(open, { errors: {}, message: '' })
	busy.value = true
	try {
		const data = await api.expenses.reverse(props.companyId, expense.value.id, open.date, open.reason)
		confirm.value = null
		// The closed dialog must not ask about its reason any more
		await nextTick()
		showSuccess(t('faktura', 'Reversal {number} booked', { number: data.expense.number }))
		emit('open', data.expense.id)
	} catch (e) {
		open.errors = e.fields ?? {}
		open.message = hasFieldErrors(e) ? '' : errorText(e)
	} finally {
		busy.value = false
	}
	return false
}

function remove() {
	confirm.value = { kind: 'delete' }
}

async function doRemove() {
	confirm.value = null
	try {
		await api.expenses.remove(props.companyId, expense.value.id, await update.settle(revision))
		discarded = true
		emit('close')
	} catch (e) {
		if (!isConflict(e)) {
			showError(errorText(e))
		}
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
		positions.value = null
	} catch {
		// closed without choosing
		return
	}
	await scanReceipt(form.value.filePath)
}

const scanning = ref(false)

/** positions of the e-invoice, to split the lines into; null for any other receipt */
const positions = ref(null)

// A draft from the receipt inbox or an upload was read before it was opened
watch(() => (readonly.value || !/\.(pdf|xml)$/i.test(fileName.value ?? '') ? null : expense.value?.fileId ?? null), async (fileId) => {
	positions.value = null
	if (fileId === null) {
		return
	}
	try {
		const found = (await api.expenses.positions(props.companyId, expense.value.id)).positions
		if (fileId === expense.value?.fileId && !form.value.filePath && !form.value.clearFile) {
			positions.value = found
		}
	} catch {
		// Without them the expense is split by hand
	}
})

/** @param {object} suggestion receipt-scan suggestion */
function showScan(suggestion) {
	const keys = ['supplierName', 'supplierVatId', 'receiptNumber', 'receiptDate', 'vatCase']
	const before = Object.fromEntries(keys.map((k) => [k, form.value[k]]))
	const linesTaken = applyScan(form.value, suggestion, usualVatRate(props.options), categories.value)
	scanned.value = new Set(keys.filter((k) => form.value[k] !== before[k]))
	scannedLines.value = linesTaken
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
		// With the Nextcloud Assistant the rule-based reading comes along; it is used if the AI takes too long
		const fallback = result.suggestion ?? null
		if (result.status === 'pending') {
			message.value = { type: 'info', text: result.ai ? t('faktura', 'Reading the receipt with AI …') : t('faktura', 'Recognising text …') }
			for (let i = 0; i < 40 && result.status === 'pending' && form.value.filePath === path; i++) {
				await new Promise((resolve) => setTimeout(resolve, 3000))
				result = { ...result, ...await api.expenses.scanResult(props.companyId, result.taskId) }
			}
			if (result.status !== 'done' && fallback) {
				result = { status: 'done', suggestion: fallback }
			} else if (result.status !== 'done') {
				message.value = null
			}
		}
		if (result.status === 'done' && form.value.filePath === path) {
			showScan(result.suggestion)
			positions.value = result.suggestion.positions ?? null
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
	f.lines.push(...result.lines.map((l) => ({ ...l, amount: inputDecimal(l.amount), privatePercent: '0' })))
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
	positions.value = null
}

// The options may arrive after the form (without a rate, the line would count as 0 %),
// or change with the company: then the usual rate of the other country goes
let usualRate = usualVatRate(props.options)
watch(() => usualVatRate(props.options), (rate) => {
	if (rate === '') {
		return
	}
	for (const line of form.value.lines) {
		if (!line.vatRate || (isNew.value && line.vatRate === usualRate)) {
			line.vatRate = rate
		}
	}
	usualRate = rate
})

/** the save under way and the user leaving meanwhile */
let inFlight = null
let saveEnded = null
let leaving = false

/** nothing to keep any more: deleted, or the user chose to leave without saving */
let discarded = false
// Still here after all and typed on: ask again
watch(() => JSON.stringify(payload()), () => {
	discarded = false
})

/** Asks before leaving with input that is not saved */
async function beforeLeave() {
	if (saving.value) {
		// Whether something is lost is only known afterwards; the view chosen now is shown, not the new expense
		leaving = true
		await inFlight
		leaving = false
	}
	if (!dirty.value || discarded) {
		return true
	}
	discarded = await confirmAction({
		title: t('faktura', 'Leave this expense without saving?'),
		lines: [t('faktura', 'This expense is not saved yet. What was entered is lost.')],
		action: t('faktura', 'Leave without saving'),
		destructive: true,
	})
	return discarded
}

/** @param {BeforeUnloadEvent} event closing the tab with unsaved input */
function onBeforeUnload(event) {
	if (dirty.value) {
		event.preventDefault()
	}
}

onBeforeUnmount(() => {
	setLeaveGuard(null)
	window.removeEventListener('beforeunload', onBeforeUnload)
})

/** The categories name the form fields of the country */
async function loadCategories() {
	const { companyId } = props
	const list = await api.expenses.categories(companyId)
	if (companyId === props.companyId) {
		categories.value = list.map((c) => ({ ...c, text: c.formField ? `${c.label} (${c.formField.split(' ')[0]})` : c.label }))
	}
}

// A new expense stays open when the company changes
watch(() => props.companyId, () => loadCategories().catch((e) => {
	message.value = { type: 'error', text: errorText(e) }
}))

onMounted(async () => {
	setLeaveGuard(beforeLeave)
	window.addEventListener('beforeunload', onBeforeUnload)
	try {
		await loadCategories()
		if (!isNew.value) {
			fill(await api.expenses.get(props.companyId, props.id))
			if (bookAfterOpen !== null && String(bookAfterOpen) === String(props.id)) {
				confirm.value = { kind: 'book' }
			}
			bookAfterOpen = null
		} else {
			savedJson.value = JSON.stringify(payload())
		}
	} catch (e) {
		savedJson.value = JSON.stringify(payload())
		message.value = { type: 'error', text: errorText(e) }
	} finally {
		loading.value = false
	}
})

/** Lines of a booked expense that should be in the asset register but are not */
const assetLines = ref([])

watch(() => booked.value && !expense.value.reversesId && serverLines.value.some((l) => ['depreciation', 'low_value_assets'].includes(l.category)), async (possible) => {
	assetLines.value = []
	if (!possible) {
		return
	}
	try {
		const list = await api.assets.candidates(props.companyId)
		assetLines.value = list.filter((c) => c.expenseId === expense.value?.id && c.needsAsset)
	} catch {
		// Only a hint; the cash-basis summary shows it as well
	}
})

/** Opens the fixed-cost dialog prefilled with this expense. */
async function toFixedCost() {
	if (!readonly.value && dirty.value && (await save(true)) === null) {
		return
	}
	setPrefill(fixedCostFromExpense(expense.value, serverLines.value))
	emit('fixedCost')
}
</script>

<style scoped>
.expense-editor__link {
	text-decoration: underline;
}

.expense-editor__asset {
	margin-top: 8px;
}

.expense-editor__turn {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 8px;
}

.expense-editor {
	min-height: 100%;
}

.expense-editor__reload {
	margin-top: 8px;
}

.expense-editor__loading {
	margin-top: 48px;
}

.expense-editor__content {
	padding: 16px 16px 48px;
	max-width: 1440px;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

/* Receipt on the left, what it says on the right */
.expense {
	display: grid;
	grid-template-columns: minmax(0, 5fr) minmax(0, 6fr);
	gap: 16px;
	align-items: start;
}

.receipt {
	position: sticky;
	top: 72px;
	display: flex;
	flex-direction: column;
	background-color: var(--color-background-dark);
	border-radius: var(--border-radius-container, 12px);
	overflow: hidden;
}

.receipt__frame,
.receipt__image,
.receipt__empty {
	width: 100%;
	height: calc(100vh - 220px);
	min-height: 360px;
	border: none;
}

.receipt__frame {
	background-color: white;
}

.receipt__image {
	object-fit: contain;
	object-position: top;
}

.receipt__empty {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: 8px;
	padding: 24px;
	text-align: center;
	color: var(--color-text-maxcontrast);
	overflow-wrap: anywhere;
}

.receipt__bar {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px;
	padding: 8px 10px;
	border-top: 1px solid var(--color-border);
	background-color: var(--color-main-background);
}

.receipt__name {
	min-width: 0;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

a.receipt__name {
	text-decoration: underline;
}

.receipt__spacer {
	flex: 1;
}

.expense__form {
	display: flex;
	flex-direction: column;
	gap: 14px;
}

.sidecard {
	background-color: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container, 12px);
	padding: 14px 16px;
	margin: 0;
}

.sidecard h3 {
	margin: 0;
	font-size: 1em;
	font-weight: bold;
}

.expense__grid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 12px 14px;
	align-items: start;
}

.expense__grid > * {
	margin: 0 !important;
}

.expense__wide {
	grid-column: 1 / -1;
}

.expense__lineshead {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
	margin-bottom: 8px;
}

.eline {
	display: grid;
	grid-template-columns: repeat(6, minmax(0, 1fr));
	gap: 10px;
	align-items: start;
	position: relative;
	padding: 12px 28px 12px 0;
	border-top: 1px solid var(--color-border);
}

.eline > * {
	margin: 0 !important;
}

.eline__category,
.eline__description {
	grid-column: span 3;
}

.eline__amount,
.eline__deductible {
	grid-column: span 2;
}

.eline__vehicle,
.eline__note {
	grid-column: 1 / -1;
}

.eline__note {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.eline__tax {
	grid-column: 1 / -1;
	text-align: end;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}

.eline__remove {
	position: absolute !important;
	inset-inline-end: -8px;
	top: -2px;
}

.expense__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}

/* Values read from the receipt: check before booking */
.scanned :deep(input),
.eline.scanned {
	box-shadow: inset 3px 0 0 var(--color-primary-element);
}

.totals {
	font-variant-numeric: tabular-nums;
}

.totals > div {
	display: flex;
	justify-content: space-between;
	gap: 12px;
	padding: 2px 0;
}

.totals__gross {
	margin-top: 6px;
	padding-top: 8px !important;
	border-top: 1px solid var(--color-border-dark);
	font-size: 1.3em;
	font-weight: bold;
}

.totals p {
	margin: 6px 0 0;
}

.muted {
	color: var(--color-text-maxcontrast);
}

.num {
	font-variant-numeric: tabular-nums;
}

@media (max-width: 1100px) {
	.expense {
		grid-template-columns: minmax(0, 1fr);
	}

	.receipt {
		position: static;
	}

	.receipt__frame,
	.receipt__image,
	.receipt__empty {
		height: 50vh;
	}
}

@media (max-width: 600px) {
	.expense-editor__content {
		padding: 8px 8px 48px;
	}

	.expense__grid {
		grid-template-columns: minmax(0, 1fr);
	}

	.eline > * {
		grid-column: 1 / -1;
	}

	.eline > .eline__small {
		grid-column: span 3;
	}

	/* Without a receipt the placeholder needs no half screen */
	.receipt__empty {
		height: auto;
		min-height: 120px;
	}
}
</style>
