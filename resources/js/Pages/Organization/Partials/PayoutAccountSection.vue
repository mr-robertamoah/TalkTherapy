<script setup>
// SCRUM-544 (P8-4): the organisation dashboard's "Payout account" section -- where a provider organisation's revenue
// share is paid. Every owner and admin sees it (masked number only); only an owner of a verified provider adds or
// changes it, and only an owner sees the tax identification number (the server leaves it out for anyone else). The
// server decides all of that (OrganizationPayoutAccountService::getDashboardSection()); this only shows it.
import { computed, ref, useId, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import PageSection from '@/Components/PageSection.vue';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import Select from '@/Components/Select.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SimulatedBadge from '@/Components/SimulatedBadge.vue';
import SimulatedPayoutDetailsWarning from '@/Components/SimulatedPayoutDetailsWarning.vue';
import useFormat from '@/Composables/useFormat';
import ContactSupportLink from '@/Components/ContactSupportLink.vue';
import { asksToContactSupport } from '@/Support/contactSupport';
import { t } from '@/Support/i18n';

const props = defineProps({
    organizationId: {
        type: [Number, String],
        required: true,
    },
    legalName: {
        type: String,
        default: null,
    },
    // { account, isOwner, canEdit, changeBlockedUntil, changeBlockedUntilLabel, canTakeRevenueShare, waitHours }
    section: {
        type: Object,
        required: true,
    },
})

const emit = defineEmits(['alert'])

const { formatDate, formatDateTime } = useFormat()

const account = computed(() => props.section.account)
const hours = computed(() => props.section.waitHours)
const hasTaxNumber = computed(() => !!account.value && 'taxIdentificationNumber' in account.value)

// Literal keys (tests/js/i18n.test.mjs).
const STATUS = {
    PENDING_REVIEW: { label: () => t('organizations.payout_account.status.pending_review'), classes: 'bg-amber-100 text-amber-800' },
    APPROVED: { label: () => t('organizations.payout_account.status.approved'), classes: 'bg-green-100 text-green-800' },
    REJECTED: { label: () => t('organizations.payout_account.status.rejected'), classes: 'bg-red-100 text-red-800' },
}
const status = computed(() => STATUS[account.value?.status] ?? null)
const typeLabel = (type) => (type === 'MOBILE_MONEY' ? t('organizations.payout_account.mobile_money') : t('organizations.payout_account.bank_account'))

// ---- The owner's form ----

const id = useId()
const formId = `organization-payout-account-${id}`
const showForm = ref(false)
const supportedCurrencies = usePage().props.supportedCurrencies ?? []
const defaultCurrency = supportedCurrencies.includes('GHS') ? 'GHS' : (supportedCurrencies[0] ?? '')
const typeOptions = computed(() => [
    { name: t('organizations.payout_account.bank_account'), value: 'NUBAN' },
    { name: t('organizations.payout_account.mobile_money'), value: 'MOBILE_MONEY' },
])
const currencyOptions = computed(() => supportedCurrencies.map((code) => ({ name: code, value: code })))

const form = useForm({ type: 'NUBAN', bankCode: '', accountNumber: '', currency: defaultCurrency, taxIdentificationNumber: '' })

watch(showForm, (open) => {
    if (!open) return
    form.clearErrors()
    form.type = account.value?.type ?? 'NUBAN'
    form.bankCode = ''
    form.accountNumber = ''
    form.currency = account.value?.currency ?? defaultCurrency
    form.taxIdentificationNumber = account.value?.taxIdentificationNumber ?? ''
})

function close() {
    if (!form.processing) showForm.value = false
}

function submit() {
    form.post(route('organizations.payout_account.store', { organizationId: props.organizationId }), {
        preserveScroll: true,
        onSuccess: () => {
            showForm.value = false
            emit('alert', { type: 'success', message: t('organizations.payout_account.saved') })
        },
    })
}
</script>

<template>
    <PageSection id="payout-account" class="scroll-mt-4" :title="t('organizations.payout_account.title')">
        <template v-if="section.canEdit" #actions>
            <PrimaryButton v-if="account" @click="showForm = true">{{ t('organizations.payout_account.change') }}</PrimaryButton>
            <PrimaryButton v-else @click="showForm = true">{{ t('organizations.payout_account.add') }}</PrimaryButton>
        </template>

        <p class="text-sm text-gray-600">{{ t('organizations.payout_account.intro', { hours }) }}</p>

        <p v-if="!section.canTakeRevenueShare" class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            {{ t('organizations.payout_account.not_eligible') }}
        </p>

        <!-- SCRUM-553: no change for 72 hours after an owner or admin is removed or demoted (the server refuses it too). -->
        <p v-if="section.changeBlockedUntil" class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            {{ t('organizations.payout_account.cooldown', { date: section.changeBlockedUntilLabel }) }}
        </p>

        <p v-if="!account" class="mt-4 text-sm text-gray-700">{{ t('organizations.payout_account.none') }}</p>

        <template v-else>
            <div class="mt-4 flex flex-wrap items-center gap-2">
                <span v-if="status" class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="status.classes">{{ status.label() }}</span>
                <SimulatedBadge v-if="account.isSimulated" />
                <span v-if="account.submittedAt" class="text-xs text-gray-600">{{ t('organizations.payout_account.submitted', { date: formatDate(account.submittedAt) }) }}</span>
            </div>

            <p v-if="account.status === 'PENDING_REVIEW'" class="mt-2 text-sm text-gray-700">{{ t('organizations.payout_account.pending_note') }}</p>
            <template v-else-if="account.status === 'APPROVED'">
                <p v-if="account.isUsableForPayouts" class="mt-2 text-sm text-green-800">{{ t('organizations.payout_account.ready') }}</p>
                <p v-else class="mt-2 text-sm text-gray-700">{{ t('organizations.payout_account.waiting_until', { date: formatDateTime(account.usableFrom) }) }}</p>
            </template>
            <div v-else-if="account.status === 'REJECTED'" class="mt-2 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-900">
                <p class="whitespace-pre-line break-words">{{ t('organizations.payout_account.rejected_reason', { reason: account.rejectionReason ?? '' }) }}</p>
                <p class="mt-1">{{ t('organizations.payout_account.rejected_note') }}</p>
            </div>

            <dl class="mt-4 grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="font-semibold text-gray-700">{{ t('organizations.payout_account.type') }}</dt>
                    <dd class="text-gray-900">{{ typeLabel(account.type) }}</dd>
                </div>
                <div>
                    <dt class="font-semibold text-gray-700">{{ t('organizations.payout_account.bank') }}</dt>
                    <dd class="break-words text-gray-900">{{ account.bankName || '--' }}</dd>
                </div>
                <div>
                    <dt class="font-semibold text-gray-700">{{ t('organizations.payout_account.account_name') }}</dt>
                    <dd class="break-words text-gray-900">{{ account.accountName }}</dd>
                </div>
                <div>
                    <dt class="font-semibold text-gray-700">{{ t('organizations.payout_account.account_number') }}</dt>
                    <dd class="text-gray-900">{{ account.maskedAccountNumber }}</dd>
                </div>
                <div>
                    <dt class="font-semibold text-gray-700">{{ t('organizations.payout_account.currency') }}</dt>
                    <dd class="text-gray-900">{{ account.currency }}</dd>
                </div>
                <div v-if="hasTaxNumber">
                    <dt class="font-semibold text-gray-700">{{ t('organizations.payout_account.tax_number') }}</dt>
                    <dd class="break-words text-gray-900">{{ account.taxIdentificationNumber || t('organizations.payout_account.tax_number_none') }}</dd>
                </div>
            </dl>
        </template>

        <p v-if="!section.isOwner" class="mt-4 text-xs text-gray-600">{{ t('organizations.payout_account.owner_only') }}</p>
    </PageSection>

    <Modal
        v-if="section.canEdit"
        :show="showForm"
        size="md"
        :title="account ? t('organizations.payout_account.form.change_title') : t('organizations.payout_account.form.add_title')"
        :closeable="!form.processing"
        padded
        @close="close"
    >
        <form :id="formId" class="space-y-4" novalidate @submit.prevent="submit">
            <p v-if="legalName" class="text-sm text-gray-600">{{ t('organizations.payout_account.form.intro', { legal: legalName }) }}</p>
            <p v-else class="text-sm text-gray-600">{{ t('organizations.payout_account.form.intro_no_legal') }}</p>
            <SimulatedPayoutDetailsWarning />
            <p v-if="account" class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                {{ t('organizations.payout_account.form.change_warning', { hours }) }}
            </p>

            <div>
                <InputLabel :for="`${formId}-type`" :value="t('organizations.payout_account.form.type')" />
                <Select :id="`${formId}-type`" v-model="form.type" class="mt-1 block w-full" :options="typeOptions" />
                <InputError class="mt-2" :message="form.errors.type" />
            </div>

            <div>
                <InputLabel v-if="form.type === 'MOBILE_MONEY'" :for="`${formId}-bank`" :value="t('organizations.payout_account.form.network_code')" />
                <InputLabel v-else :for="`${formId}-bank`" :value="t('organizations.payout_account.form.bank_code')" />
                <TextInput :id="`${formId}-bank`" v-model="form.bankCode" type="text" class="mt-1 block w-full" maxlength="16" required autocomplete="off" />
                <InputError class="mt-2" :message="form.errors.bankCode" />
            </div>

            <div>
                <InputLabel v-if="form.type === 'MOBILE_MONEY'" :for="`${formId}-number`" :value="t('organizations.payout_account.form.mobile_money_number')" />
                <InputLabel v-else :for="`${formId}-number`" :value="t('organizations.payout_account.form.account_number')" />
                <TextInput
                    :id="`${formId}-number`"
                    v-model="form.accountNumber"
                    type="text"
                    inputmode="numeric"
                    class="mt-1 block w-full"
                    maxlength="32"
                    required
                    autocomplete="off"
                    :aria-describedby="`${formId}-number-hint`"
                />
                <p :id="`${formId}-number-hint`" class="mt-1 text-xs text-gray-600">{{ t('organizations.payout_account.form.account_number_hint') }}</p>
                <InputError class="mt-2" :message="form.errors.accountNumber" />
            </div>

            <div>
                <InputLabel :for="`${formId}-currency`" :value="t('organizations.payout_account.form.currency')" />
                <Select :id="`${formId}-currency`" v-model="form.currency" class="mt-1 block w-full sm:w-40" :options="currencyOptions" />
                <InputError class="mt-2" :message="form.errors.currency" />
            </div>

            <div>
                <InputLabel :for="`${formId}-tin`" :value="t('organizations.payout_account.form.tax_number')" />
                <TextInput
                    :id="`${formId}-tin`"
                    v-model="form.taxIdentificationNumber"
                    type="text"
                    class="mt-1 block w-full"
                    maxlength="32"
                    autocomplete="off"
                    :aria-describedby="`${formId}-tin-hint`"
                />
                <p :id="`${formId}-tin-hint`" class="mt-1 text-xs text-gray-600">{{ t('organizations.payout_account.form.tax_number_hint') }}</p>
                <InputError class="mt-2" :message="form.errors.taxIdentificationNumber" />
            </div>

            <InputError :message="form.errors.alert" role="alert" />
            <!-- SCRUM-583: too many account checks asks them to contact support (errors.alertCode). -->
            <p v-if="form.errors.alert && asksToContactSupport(form.errors.alertCode)" class="text-sm"><ContactSupportLink /></p>
        </form>

        <template #footer>
            <SecondaryButton :disabled="form.processing" @click="close">{{ t('organizations.payout_account.form.cancel') }}</SecondaryButton>
            <PrimaryButton :form="formId" :busy="form.processing">{{ t('organizations.payout_account.form.submit') }}</PrimaryButton>
        </template>
    </Modal>
</template>
