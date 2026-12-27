<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Card from '@/Components/Card.vue';
import Alert from '@/Components/Alert.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import Select from '@/Components/Select.vue';
import SimulatedBadge from '@/Components/SimulatedBadge.vue';
import useAlert from '@/Composables/useAlert';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import axios from 'axios';
import useFormat from '@/Composables/useFormat';
import { t } from '@/Support/i18n';

// TT-7.3b-i/SCRUM-240: org-admin "add/replace payment method" screen -- the TT-7.3b-a backend
// (organization_payment_instruments, InitiateOrganizationPaymentInstrumentRegistrationAction) had
// no controller/route/UI of its own until this ticket. The registration flow is a real Paystack
// hosted-checkout redirect (there's no free "just verify this card" call), so this mirrors
// usePayment.js's initiate()/redirect shape, not UpdateCounsellorPayoutDestination.vue's
// synchronous post-and-redirect-back one -- that flow (bank/momo) never leaves this app.
// SCRUM-566 (SCRUM-561): while payments are simulated on this server (the shared paymentsSimulated prop) there is no
// checkout: the same request comes straight back with a simulated card saved. The page says so, and warns against
// entering real card details; a simulated card on file is labelled.

const props = defineProps({
    organization: {
        type: Object,
        required: true,
    },
    paymentInstrument: {
        type: Object,
        default: null,
    },
    verificationAmounts: {
        type: Array,
        required: true,
    },
})

const { alertData, clearAlertData, setAlertData } = useAlert()

const paymentsSimulated = computed(() => usePage().props.paymentsSimulated === true)

const supportedCurrencies = usePage().props.supportedCurrencies ?? []
const defaultCurrency = props.paymentInstrument?.currency
    ?? (supportedCurrencies.includes('GHS') ? 'GHS' : (supportedCurrencies[0] ?? ''))
const currencyOptions = computed(() => supportedCurrencies.map(code => ({ name: code, value: code })))

const currency = ref(defaultCurrency)
const currencyError = ref('')
const initiating = ref(false)

// Read once at mount, same as usePayment.js's own transactionStatus computed -- Inertia only
// flashes this on the single request right after Paystack's redirect lands the admin back here.
const transactionStatus = usePage().props.transactionStatus ?? null
const statusDismissed = ref(false)

const STATUS_MESSAGES = {
    SUCCESS: 'Payment method verified and saved.',
    FAILED: 'The verification charge failed. Please try again.',
    ABANDONED: 'We have not yet confirmed the verification charge. If you completed checkout, this may update shortly -- otherwise, feel free to try again.',
    PENDING: 'We have not yet confirmed the verification charge. If you completed checkout, this may update shortly -- otherwise, feel free to try again.',
}

const showStatusBanner = computed(() => !!transactionStatus && !statusDismissed.value)
const statusBannerType = computed(() => transactionStatus === 'SUCCESS' ? 'success' : 'failed')
const statusBannerMessage = computed(() => STATUS_MESSAGES[transactionStatus] ?? '')

const verificationAmountForSelectedCurrency = computed(() => {
    return props.verificationAmounts.find(entry => entry.currency === currency.value)?.amount ?? null
})

// SCRUM-525: the shared money formatting (`--` when there's no amount).
const { formatMoneyOrDash: formatMoney } = useFormat()

async function registerPaymentInstrument() {
    if (!currency.value) {
        currencyError.value = 'Please choose a currency.'
        return
    }
    currencyError.value = ''
    initiating.value = true

    try {
        const { data } = await axios.post(
            route('organizations.payment_instrument.initiate', { organizationId: props.organization.id }),
            { currency: currency.value }
        )
        window.location.href = data.authorizationUrl
    } catch (err) {
        initiating.value = false
        setAlertData({
            show: true,
            type: 'failed',
            message: err.response?.data?.message || 'Something unfortunate happened while starting payment-method verification. Please try again later.',
        })
    }
}
</script>

<template>
    <Head title="Payment Method" />

    <AuthenticatedLayout>
        <div class="my-8 w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-0 space-y-8">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <div class="text-2xl font-bold text-gray-900">{{ organization.name }} &mdash; Payment Method</div>
                    <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                </div>
                <Link :href="route('organizations.dashboard', { organizationId: organization.id })" class="text-sm text-blue-600 hover:underline">back to dashboard</Link>
            </div>

            <div
                v-if="showStatusBanner"
                class="rounded-lg p-4 border flex items-start justify-between"
                :class="statusBannerType === 'success' ? 'bg-green-50 border-green-200 text-green-800' : 'bg-red-50 border-red-200 text-red-800'"
            >
                <span>{{ statusBannerMessage }}</span>
                <button type="button" class="text-xs underline ml-4" @click="statusDismissed = true">dismiss</button>
            </div>

            <Card>
                <div class="flex flex-wrap items-center gap-2 text-lg font-medium text-gray-900">
                    Current Payment Method
                    <SimulatedBadge v-if="paymentInstrument?.isSimulated" />
                </div>

                <div v-if="paymentInstrument" class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm text-gray-700">
                    <div><span class="font-semibold">Card:</span> {{ paymentInstrument.maskedCardNumber }}</div>
                    <div v-if="paymentInstrument.cardType"><span class="font-semibold">Type:</span> {{ paymentInstrument.cardType }}</div>
                    <div v-if="paymentInstrument.bank"><span class="font-semibold">Bank:</span> {{ paymentInstrument.bank }}</div>
                    <div v-if="paymentInstrument.expMonth && paymentInstrument.expYear">
                        <span class="font-semibold">Expires:</span> {{ paymentInstrument.expMonth }}/{{ paymentInstrument.expYear }}
                    </div>
                    <div><span class="font-semibold">Currency:</span> {{ paymentInstrument.currency }}</div>
                    <div v-if="paymentInstrument.pendingCreditAmount">
                        <span class="font-semibold">Pending credit:</span> {{ formatMoney(paymentInstrument.pendingCreditAmount, paymentInstrument.currency) }}
                    </div>
                </div>
                <p v-else class="mt-2 text-sm text-gray-500 italic">No payment method on file yet.</p>
            </Card>

            <Card>
                <div class="text-lg font-medium text-gray-900">{{ paymentInstrument ? 'Replace Payment Method' : 'Add Payment Method' }}</div>
                <div
                    v-if="paymentsSimulated"
                    role="note"
                    class="mt-2 rounded-md border border-dashed border-violet-400 bg-violet-50 p-3 text-sm text-violet-900"
                >
                    <p class="font-semibold">{{ t('organizations.payment_instrument.simulated.title') }}</p>
                    <p class="mt-1">{{ t('organizations.payment_instrument.simulated.body') }}</p>
                </div>
                <div v-else class="mt-1 text-sm text-gray-600">
                    You'll be redirected to a secure Paystack checkout page to enter your card details. A small,
                    nominal verification charge is made (there's no free way to just verify a card) and credited
                    toward this organization's future billing.
                    <span v-if="paymentInstrument" class="block mt-1 font-medium">This replaces the payment method above.</span>
                </div>

                <form @submit.prevent="registerPaymentInstrument" class="mt-4">
                    <div class="mb-4 max-w-[220px]">
                        <InputLabel for="currency" value="Currency" />
                        <Select
                            id="currency"
                            class="mt-1 block w-full"
                            v-model="currency"
                            :options="currencyOptions"
                            :default-option="'currency'"
                        />
                        <InputError class="mt-2" :message="currencyError" />
                        <p v-if="verificationAmountForSelectedCurrency != null" class="mt-2 text-xs text-gray-500">
                            Verification charge: {{ formatMoney(verificationAmountForSelectedCurrency, currency) }}
                        </p>
                    </div>

                    <PrimaryButton :busy="initiating">
                        {{ initiating ? 'redirecting to checkout...' : (paymentInstrument ? 'replace payment method' : 'add payment method') }}
                    </PrimaryButton>
                </form>
            </Card>
        </div>
    </AuthenticatedLayout>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
