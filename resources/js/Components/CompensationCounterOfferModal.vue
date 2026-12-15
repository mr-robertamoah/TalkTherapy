<script setup>
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import Select from '@/Components/Select.vue';
import useErrorHandler from '@/Composables/useErrorHandler';
import { compensationPayload, revenueShareBps, revenueSharePercent } from '@/Support/organizationStatus';
import { t } from '@/Support/i18n';

// Sourced from config('currencies.supported') (shared via Inertia), not a free-text field --
// matches this codebase's existing precedent (UpdateCounsellorPricing.vue, GroupTherapyFormModal.vue).
const supportedCurrencies = usePage().props.supportedCurrencies ?? []
const defaultCurrency = supportedCurrencies.includes('USD') ? 'USD' : (supportedCurrencies[0] ?? '')
const currencyOptions = supportedCurrencies.map(code => ({ name: code, value: code }))

// The one compensation-terms form, for both sides of a negotiation:
// - `request`: countering a pending proposal -- Organization/Partials/RequestQueueSection.vue (an org admin countering
//   a counsellor) and Organization/Partials/MyOrganizationRequestQueueSection.vue (a counsellor countering the org);
//   SCRUM-167 extracted it once the second needed the same form.
// - `affiliation` (SCRUM-519): an org admin proposing terms for an affiliation (Organization/Partials/CounsellorsSection.vue)
//   -- organization_counsellors.compensations.store. Same fields and validation either way.
const props = defineProps({
    request: {
        default: null,
    },
    affiliation: {
        type: Object,
        default: null,
    },
    // The counsellor's name, for the proposal's title.
    counsellorName: {
        type: String,
        default: '',
    },
    // SCRUM-541 (P8-1): proposing -- whether the organisation may agree a revenue share (a verified provider:
    // OrganizationResource's canTakeRevenueShare). Countering reads the request's own revenueShareAllowed instead.
    allowRevenueShare: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['close', 'sent', 'alert'])
const { setErrorData } = useErrorHandler()

const FIELDS = ['type', 'amount', 'currency', 'percentage', 'basis', 'negotiatedRateAmount', 'revenueShareBps', 'expiryDays']
const form = ref(defaultForm())
const errors = ref({})
const sending = ref(false)

const proposing = computed(() => !props.request && !!props.affiliation)
const open = computed(() => !!props.request || !!props.affiliation)
// SCRUM-541: the share field only where the organisation could take one; the server re-checks either way.
const showRevenueShare = computed(() => (proposing.value ? props.allowRevenueShare : !!props.request?.revenueShareAllowed))
const title = computed(() => {
    if (!proposing.value) return t('organizations.terms.counter_title')

    return props.counsellorName ? t('organizations.counsellors.set_terms_for', { name: props.counsellorName }) : t('organizations.terms.propose_title')
})

// SCRUM-541: countering starts from the share on the table (if any), so it isn't dropped by accident -- clear it to
// counter without one.
function defaultForm() {
    const share = props.request ? revenueSharePercent(props.request.proposedTerms?.revenueShareBps) : null

    return { type: 'FIXED', amount: '', currency: defaultCurrency, percentage: '', basis: 'COUNSELLOR_RATE', negotiatedRateAmount: '', revenueSharePercent: share ?? '', expiryDays: '' }
}

watch(() => [props.request, props.affiliation], () => {
    form.value = defaultForm()
    errors.value = {}
})

function close() {
    if (!sending.value) emit('close')
}

async function send() {
    errors.value = {}

    if (!showRevenueShare.value) form.value.revenueSharePercent = ''
    if (Number.isNaN(revenueShareBps(form.value.revenueSharePercent))) {
        errors.value = { revenueShareBps: t('organizations.revenue_share.invalid') }
        return
    }

    sending.value = true

    const url = proposing.value
        ? route('organization_counsellors.compensations.store', { organizationCounsellorId: props.affiliation.id })
        : route('requests.compensation_counter_offer', { requestId: props.request.id })

    await axios.post(url, compensationPayload(form.value))
        .then((res) => {
            if (!proposing.value) emit('alert', { type: 'success', message: t('organizations.terms.sent') })
            emit('sent', res.data?.proposal ?? null)
        })
        .catch((err) => {
            // Laravel's validation shape is {field: [messages]} -- setErrorData unwraps each to
            // a plain string InputError can render, rather than displaying the raw array.
            if (err.response?.data?.errors) {
                setErrorData(errors, err.response.data.errors, FIELDS)
            }
            emit('alert', { type: 'failed', message: err.response?.data?.message ?? t('organizations.terms.failed') })
        })

    sending.value = false
}
</script>

<template>
    <Modal :show="open" size="md" :title="title" :closeable="!sending" padded @close="close">
        <form v-if="open" id="compensation-terms-form" class="space-y-4" @submit.prevent="send">
            <p v-if="proposing" class="text-sm text-gray-600">{{ t('organizations.terms.propose_intro') }}</p>

            <div>
                <InputLabel for="compensation-type" :value="t('organizations.terms.type')" />
                <select id="compensation-type" v-model="form.type" class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm">
                    <option value="FIXED">{{ t('organizations.terms.fixed') }}</option>
                    <option value="PERCENTAGE">{{ t('organizations.terms.percentage') }}</option>
                    <option value="FREE">{{ t('organizations.terms.free') }}</option>
                </select>
                <InputError class="mt-2" :message="errors.type" />
            </div>

            <template v-if="form.type === 'FIXED'">
                <div>
                    <InputLabel for="compensation-amount" :value="t('organizations.terms.amount')" />
                    <TextInput id="compensation-amount" type="number" min="1" step="1" class="mt-1 block w-full" v-model="form.amount" />
                    <InputError class="mt-2" :message="errors.amount" />
                </div>
                <div>
                    <InputLabel for="compensation-currency" :value="t('organizations.terms.currency')" />
                    <Select id="compensation-currency" class="mt-1 block w-full" v-model="form.currency" :options="currencyOptions" />
                    <InputError class="mt-2" :message="errors.currency" />
                </div>
            </template>

            <template v-if="form.type === 'PERCENTAGE'">
                <div>
                    <InputLabel for="compensation-percentage" :value="t('organizations.terms.percentage_value')" />
                    <TextInput id="compensation-percentage" type="number" min="1" max="100" step="1" class="mt-1 block w-full" v-model="form.percentage" />
                    <InputError class="mt-2" :message="errors.percentage" />
                </div>
                <div>
                    <InputLabel for="compensation-basis" :value="t('organizations.terms.basis')" />
                    <select id="compensation-basis" v-model="form.basis" class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm">
                        <option value="COUNSELLOR_RATE">{{ t('organizations.terms.counsellor_rate') }}</option>
                        <option value="NEGOTIATED_RATE">{{ t('organizations.terms.negotiated_rate') }}</option>
                    </select>
                    <InputError class="mt-2" :message="errors.basis" />
                </div>
                <div v-if="form.basis === 'NEGOTIATED_RATE'">
                    <InputLabel for="compensation-negotiated-rate" :value="t('organizations.terms.negotiated_rate_amount')" />
                    <TextInput id="compensation-negotiated-rate" type="number" min="1" step="1" class="mt-1 block w-full" v-model="form.negotiatedRateAmount" />
                    <InputError class="mt-2" :message="errors.negotiatedRateAmount" />
                </div>
            </template>

            <div v-if="showRevenueShare">
                <InputLabel for="compensation-revenue-share" :value="t('organizations.revenue_share.label')" />
                <TextInput id="compensation-revenue-share" type="number" min="0" max="100" step="0.01" inputmode="decimal" class="mt-1 block w-full" aria-describedby="compensation-revenue-share-hint" v-model="form.revenueSharePercent" />
                <p id="compensation-revenue-share-hint" class="mt-1 text-xs text-gray-500">{{ t('organizations.revenue_share.hint') }}</p>
                <InputError class="mt-2" :message="errors.revenueShareBps" />
            </div>

            <div>
                <InputLabel for="compensation-expiry" :value="t('organizations.terms.expiry')" />
                <TextInput id="compensation-expiry" type="number" min="1" max="30" step="1" class="mt-1 block w-full" v-model="form.expiryDays" />
                <InputError class="mt-2" :message="errors.expiryDays" />
            </div>
        </form>

        <template #footer>
            <SecondaryButton :disabled="sending" @click="close">{{ t('organizations.terms.cancel') }}</SecondaryButton>
            <PrimaryButton form="compensation-terms-form" :busy="sending">{{ proposing ? t('organizations.terms.propose') : t('organizations.terms.counter') }}</PrimaryButton>
        </template>
    </Modal>
</template>
