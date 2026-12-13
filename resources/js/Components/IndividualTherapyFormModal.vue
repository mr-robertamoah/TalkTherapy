<script setup>
import { computed, inject, ref, watch, watchEffect } from 'vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextBox from '@/Components/TextBox.vue';
import FormLoader from '@/Components/FormLoader.vue';
import Modal from '@/Components/Modal.vue';
import useErrorHandler from "@/Composables/useErrorHandler";
import useAlert from "@/Composables/useAlert";
import Alert from "./Alert.vue";
import PrimaryButton from "./PrimaryButton.vue";
import Checkbox from "./Checkbox.vue";
import InPersonNote from "./InPersonNote.vue";
import Select from "./Select.vue";
import ProfileCaseSection from "@/Pages/Profile/Partials/ProfileCaseSection.vue";
import CounsellorComponent from './CounsellorComponent.vue';
import OpenToOffersFields from './OpenToOffers/OpenToOffersFields.vue';
import { changedOfferFields, offerSwitchesApply } from '@/Support/openToOffers';
import { usePage } from '@inertiajs/vue3';
import useEnums from '@/Composables/useEnums';

const { PaymentTypeEnum, SessionTypeEnum } = useEnums()
const { setErrorData } = useErrorHandler()
const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()
// SCRUM-153 (TT-7.2a): sourced from the backend's config('currencies.supported') (shared via
// Inertia), not hardcoded -- previously defaulted to the Cedi symbol 'GHȻ', a free-text value
// that would fail the backend's new supported-currency validation unless manually overwritten.
const supportedCurrencies = usePage().props.supportedCurrencies ?? []
// SCRUM-443: in-person is for adults only -- someone under 18 can't switch it on (they can still switch off one
// allowed before the rule; the server refuses turning it on either way).
const inPersonLocked = computed(() => usePage().props.auth.user?.isAdult === false && !therapyData.value.allowInPerson)
const defaultCurrency = supportedCurrencies.includes('GHS') ? 'GHS' : (supportedCurrencies[0] ?? '')
const currencyOptions = computed(() => supportedCurrencies.map(code => ({ name: code, value: code })))
const props = defineProps({
    show: {
        default: false,
        type: Boolean
    },
    counsellor: {
        default: null,
    }
})
const emits = defineEmits(['successful', 'closeModal'])
const { updateNewTherapy } = inject('onCreatedNewTherapy', { updateNewTherapy: null })
const loading = ref(false)
const therapyData = ref({
    'name': '',
    'backgroundStory': '',
    'anonymous': false,
    'allowInPerson': false,
    'public': false,
    'sessionType': '',
    'paymentType': '',
    'counsellorId': '',
    'per': '',
    'amount': 0,
    'inPersonAmount': 0,
    'maxSessions': 0,
    'currency': defaultCurrency,
    'cases': [],
    'strictPaymentGate': false,
    // SCRUM-501: sent only when switched on (a new therapy starts closed).
    'openToOffers': false,
    'offersShowStory': false,
})
// SCRUM-501: only for a private therapy that isn't being created for a counsellor the client already chose.
const showOfferFields = computed(() => !props.counsellor && offerSwitchesApply({ isPublic: !!therapyData.value.public }))
const therapyErrors = ref({
    'name': '',
    'backgroundStory': '',
    'anonymous': '',
    'allowInPerson': '',
    'public': '',
    'sessionType': '',
    'paymentType': '',
    'per': '',
    'amount': '',
    'currency': '',
    'maxSessions': '',
    'cases': '',
    'strictPaymentGate': '',
    'openToOffers': '',
    'offersShowStory': '',
})

watchEffect(() => {
    if (therapyData.value.sessionType == SessionTypeEnum.once && therapyData.value.paymentType == PaymentTypeEnum.paid)
        therapyData.value.per = 'PER_THERAPY'

    if (therapyData.value.sessionType == SessionTypeEnum.once)
        therapyData.value.maxSessions = '1'
})
watch(
    () => therapyData.value.paymentType,
    () => {
        if (therapyData.value.paymentType == PaymentTypeEnum.free) {
            therapyData.value.public = true
            therapyData.value.amount = ''
            therapyData.value.currency = defaultCurrency
            therapyData.value.per = ''
            therapyData.value.strictPaymentGate = false
        }
    }
)

const computedShowInPersonAmount = computed(() => {
    return therapyData.value.allowInPerson && therapyData.value.paymentType == PaymentTypeEnum.paid && therapyData.value.per == 'PER_SESSION'
})
const computedMessage = computed(() => {
    const user = usePage().props.auth.user

    if (user.emailVerifiedAt && user.dob) return ''

    if (!user.emailVerifiedAt && user.dob) return 'You must verify your email before you can create a therapy.'

    if (user.emailVerifiedAt && !user.dob) return 'You must set your date of birth before you can create a therapy.'

    return 'You must have your email verified and date of birth set before you can create a therapy.'
})
 
async function createTherapy() {
    if (!therapyData.value.name) {
        setFailedAlertData({
            message: "Name is required for a therapy.",
            time: 10000,
        });
        return
    }

    if (
        therapyData.value.paymentType == PaymentTypeEnum.paid &&
        !(therapyData.value.amount && therapyData.value.currency && therapyData.value.per)
    ) {
        setFailedAlertData({
            message: "Amount, currency and per what? All of these are required since you selected PAID payment type.",
            time: 10000,
        });
        return
    }
        
    if (
        therapyData.value.paymentType == PaymentTypeEnum.free &&
        !therapyData.value.public
    ) {
        setFailedAlertData({
            message: "FREE payment types requires that you set public to true.",
            time: 10000,
        });
        return
    }

    if (
        therapyData.value.paymentType == PaymentTypeEnum.paid &&
        therapyData.value.sessionType == SessionTypeEnum.once &&
        therapyData.value.per !== 'PER_THERAPY'
    ) {
        setFailedAlertData({
            message: "Since ONCE and PAID have been selected for session and payment types respectively, the per amount should be THERAPY.",
            time: 10000,
        });
        return
    }

    if (
        therapyData.value.sessionType == SessionTypeEnum.periodic &&
        (!therapyData.value.maxSessions || therapyData.value.maxSessions < 2)
    ) {
        setFailedAlertData({
            time: 10000,
            message: "Since PERIODIC has been selected for the session type, the maximum number of sessions must be at least 2."
        });
        return
    }

    loading.value = true

    if (props.counsellor)
        therapyData.value.counsellorId = props.counsellor.id

    if (therapyData.value.paymentType == PaymentTypeEnum.paid && therapyData.value.per == 'PER_SESSION' && !therapyData.value.inPersonAmount)
        therapyData.value.inPersonAmount = therapyData.value.amount

    const { openToOffers, offersShowStory, ...data } = therapyData.value

    await axios
    .post(route(`api.therapies.create`), {
        ...data,
        ...(showOfferFields.value ? changedOfferFields(null, { openToOffers, offersShowStory }) : {}),
        public: therapyData.value.public ? 1 : 0,
        allowInPerson: therapyData.value.allowInPerson ? 1 : 0,
        anonymous: therapyData.value.anonymous ? 1 : 0,
    })
    .then((res) => {
        console.log(res)
        
        setSuccessAlertData({
            message: 'Your therapy has been created successfully. Visit home page if you are already not there.',
            time: 10000,
        })
        
        if (updateNewTherapy)
            updateNewTherapy(res.data.therapy)
        closeModal()
    })
    .catch((err) => {
        console.log(err)
        // SCRUM-517: a validation 422 carries a message too, so this must come first or the field errors never show.
        if (err.response?.status == 422 && err.response?.data?.errors) {
            setErrorData(therapyErrors, err.response.data.errors, [
                'name', 'backgroundStory', 'anonymous', 'allowInPerson', 'public', 'sessionType',
                'paymentType', 'per', 'amount', 'currency', 'maxSessions', 'strictPaymentGate',
                'openToOffers', 'offersShowStory'
            ])
            setFailedAlertData({
                message: 'There has been a validation error. Please check your form.',
                time: 10000,
            })
            return
        }

        if (err.response?.data?.message) {
            setFailedAlertData({
                message: err.response.data.message,
                time: 10000,
            })
            return
        }

        setFailedAlertData({
            message: 'Something unfortunate happened. Please try again later.',
            time: 10000,
        })
    })
    .finally(() => {
        loading.value = false
    })
}

function clearData() {
    therapyData.value.name = ''
    therapyData.value.backgroundStory = ''
    therapyData.value.paymentType = ''
    therapyData.value.sessionType = ''
    therapyData.value.maxSessions = ''
    therapyData.value.public = false
    therapyData.value.allowInPerson = false
    therapyData.value.anonymous = false
    therapyData.value.amount = ''
    therapyData.value.currency = defaultCurrency
    therapyData.value.per = ''
    therapyData.value.cases = []
    therapyData.value.strictPaymentGate = false
    therapyData.value.openToOffers = false
    therapyData.value.offersShowStory = false
}

function closeModal() {
    clearData()
    emits('closeModal')
}
</script>

<template>
    <Modal
        :show="show"
        title="Create Individual Therapy"
        @close="closeModal"
    >
        <div class="relative">

            <div class="p-4 w-full mt-2 mb-4">
                <div v-if="computedMessage" class="mt-3 text-sm text-gray-600">{{ computedMessage }}</div>
                <div 
                    v-if="(!$page.props.auth.user?.isAdult || !$page.props.auth.user?.dob) && !$page.props.auth.user?.isWard"
                    class="mt-3 text-sm text-gray-600"
                >You need to have at least one guardian before you can create a therapy since you are not an adult or have not set your date of birth.</div>
                <hr>
            </div>

            <FormLoader class="mx-auto" :show="loading" :text="`creating individual therapy`"/>
            <div class="p-4 relative">
                <form 
                    @submit.prevent="createTherapy"
                >
                    <div class="px-4 pb-4">
                        <template v-if="counsellor">
                            <div class="p-4 rounded bg-gray-200 shadow-sm">
                                <CounsellorComponent
                                    :counsellor="counsellor"
                                    :has-view="false"
                                    :visit-page="true"
                                    class="bg-stone-200"
                                />
                            </div>
                            <hr class="my-4">
                        </template>

                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-sm text-gray-600 text-start mb-4 font-semibold">This section can be updated any time.</div>
                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="name" value="Name" />

                                <TextInput
                                    id="name"
                                    type="text"
                                    class="mt-1 block w-full"
                                    v-model="therapyData.name"
                                    required
                                    autofocus
                                />
                                
                                <InputError class="mt-2" :message="therapyErrors.name" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="backgroundStory" value="Background Story" />

                                <TextBox
                                    id="backgroundStory"
                                    class="mt-1 block w-full"
                                    v-model="therapyData.backgroundStory"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">This gives the potential counsellor a background story to start with.</div>
                                <InputError class="mt-2" :message="therapyErrors.backgroundStory" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="remember" v-model:checked="therapyData.anonymous" />
                                    <span class="ms-2 text-sm text-gray-600">Stay anonymous.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, not even your counsellor will know who you are unless you reveal yourself to him/her.</div>
                                <InputError class="mt-2" :message="therapyErrors.anonymous" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="remember" v-model:checked="therapyData.allowInPerson" :disabled="inPersonLocked" />
                                    <span class="ms-2 text-sm" :class="inPersonLocked ? 'text-gray-400' : 'text-gray-600'">Allow in person sessions.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, counsellor can schedule in-person sessions with you.</div>
                                <p v-if="inPersonLocked" class="mt-2 text-xs text-gray-600">You can't allow in-person sessions: they're for adults (18 and over) only.</p>
                                <InPersonNote :in-person="!!therapyData.allowInPerson" :anonymous="!!therapyData.anonymous" :show-adults-only="!inPersonLocked" />
                                <InputError class="mt-2" :message="therapyErrors.allowInPerson" />
                            </div>
                        </div>

                        <ProfileCaseSection
                            :addedby="{
                                type: 'User',
                                id: $page.props.auth.user?.id
                            }"
                            @on-data="(data) => {
                                therapyData.cases = [...data.map((c) => c.id)]
                            }"
                            class="rounded bg-gray-200 shadow-sm"
                        />
                        <hr class="my-4">

                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-sm text-gray-600 text-start mb-4 font-semibold">This section cannot be updated after the first session.</div>
                            <div class="mx-auto max-w-[400px]">
                                <label class="flex items-center" :disabled="therapyData.paymentType == PaymentTypeEnum.free">
                                    <Checkbox :disabled="therapyData.paymentType == PaymentTypeEnum.free" name="remember" v-model:checked="therapyData.public" />
                                    <span class="ms-2 text-sm text-gray-600">Share to public.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">Free therapies are public. Do not worry about your anonymity. If you check anonymous, you will still stay anonymous even when the therapy is shared to the public.</div>
                                <InputError class="mt-2" :message="therapyErrors.public" />
                            </div>

                            <!-- SCRUM-501: open a private therapy to offers from counsellors. -->
                            <div v-if="showOfferFields" class="mt-4 mx-auto max-w-[400px]">
                                <OpenToOffersFields
                                    v-model:open="therapyData.openToOffers"
                                    v-model:story="therapyData.offersShowStory"
                                    :minor="$page.props.auth.user?.isAdult === false"
                                    :open-error="therapyErrors.openToOffers"
                                    :story-error="therapyErrors.offersShowStory"
                                />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="sessionType" value="Session Type" />

                                <Select
                                    id="sessionType"
                                    class="mt-1 block w-full"
                                    v-model="therapyData.sessionType"
                                    autocomplete="sessionType"
                                    :options="[SessionTypeEnum.once, SessionTypeEnum.periodic]"
                                    :default-option="'select sessionType'"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">For Once, there can be only one session and therapy ends. Otherwise, counsellor can create as many sessions as possible.</div>
                                <InputError class="mt-2" :message="therapyErrors.sessionType" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapyData.sessionType == SessionTypeEnum.periodic">
                                <InputLabel for="maxSessions" value="Maximum Sessions" />

                                <TextInput
                                    id="maxSessions"
                                    type="number"
                                    class="mt-1 block w-full"
                                    v-model="therapyData.maxSessions"
                                />
                                
                                <InputError class="mt-2" :message="therapyErrors.maxSessions" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="paymentType" value="Payment Type" />

                                <Select
                                    id="paymentType"
                                    class="mt-1 block w-full"
                                    v-model="therapyData.paymentType"
                                    autocomplete="paymentType"
                                    :options="[PaymentTypeEnum.free, PaymentTypeEnum.paid]"
                                    :default-option="'select payment type'"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">If free is selected, your therapy becomes automatically public. The publicity does not affect your anonymity.</div>
                                <InputError class="mt-2" :message="therapyErrors.paymentType" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapyData.paymentType == PaymentTypeEnum.paid">
                                <div>
                                    <InputLabel for="per" value="Amount Per" />
                                    <Select
                                        id="per"
                                        class="mt-1 block w-full"
                                        v-model="therapyData.per"
                                        autocomplete="per"
                                        :options="[{name: 'Therapy', value: 'PER_THERAPY'}, {name: 'Session', value: 'PER_SESSION'}]"
                                        :default-option="'payment per?'"
                                        :disabled="therapyData.paymentType == PaymentTypeEnum.paid && therapyData.sessionType == SessionTypeEnum.once"
                                    />

                                    <div class="mt-4 flex items-start gap-2">
                                        <div class="w-[30%] max-w-[100px] shrink-0">
                                            <InputLabel for="currency" value="Currency" />
                                            <Select
                                                id="currency"
                                                class="mt-1 block w-full"
                                                v-model="therapyData.currency"
                                                :options="currencyOptions"
                                                :default-option="'currency'"
                                                required
                                            />
                                        </div>
                                        <div class="flex-1 min-w-0">
                                            <InputLabel for="amount" value="Amount" />
                                            <TextInput
                                                id="amount"
                                                type="number"
                                                class="mt-1 block w-full"
                                                v-model="therapyData.amount"
                                                required
                                            />
                                        </div>
                                    </div>
                                    
                                    <template v-if="computedShowInPersonAmount">
                                        
                                        <InputLabel class="mt-4" for="inPersonAmount" value="In-person Amount" />
                                        <TextInput
                                            id="inPersonAmount"
                                            type="number"
                                            class="mt-1 block w-full"
                                            v-model="therapyData.inPersonAmount"
                                            required
                                        />
                                    </template>
                                </div>

                                <div class="mt-2 text-xs text-gray-500">Payment will automatically be PER THERAPY when session type is ONCE.</div>
                                <div class="mt-2 text-xs text-gray-500" v-if="computedShowInPersonAmount">We recommend that in-person therapies amount should be at least twice that of your online session amount.</div>
                                <InputError class="mt-2" :message="therapyErrors.amount" />
                            </div>

                            <!-- SCRUM-221/TT-7.5a: initial value only -- once a counsellor is
                                 assigned, only they (or an admin) can change this (EnsureCanSetStrictPaymentGateAction). -->
                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapyData.paymentType == PaymentTypeEnum.paid">
                                <label class="flex items-center">
                                    <Checkbox name="strictPaymentGate" v-model:checked="therapyData.strictPaymentGate" />
                                    <span class="ms-2 text-sm text-gray-600">Require payment before you can access this therapy.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">Once a counsellor is assigned, only they can change this setting.</div>
                                <InputError class="mt-2" :message="therapyErrors.strictPaymentGate" />
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-end mt-4">

                        <PrimaryButton class="ms-4" :busy="loading">
                            create
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </div>
    </Modal>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>