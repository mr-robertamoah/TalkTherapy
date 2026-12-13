<script setup>
import { computed, ref, watch, watchEffect } from 'vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextBox from '@/Components/TextBox.vue';
import FormLoader from '@/Components/FormLoader.vue';
import Modal from '@/Components/Modal.vue';
import useAlert from "@/Composables/useAlert";
import Alert from "./Alert.vue";
import PrimaryButton from "./PrimaryButton.vue";
import Checkbox from "./Checkbox.vue";
import InPersonNote from "./InPersonNote.vue";
import Select from "./Select.vue";
import ProfileCaseSection from "@/Pages/Profile/Partials/ProfileCaseSection.vue";
import OpenToOffersFields from "./OpenToOffers/OpenToOffersFields.vue";
import { changedOfferFields, offerSwitchesApply, publicLocked } from '@/Support/openToOffers';
import { useForm, usePage } from '@inertiajs/vue3';
import useEnums from '@/Composables/useEnums';
import useTherapyFormValidation from '@/Composables/useTherapyFormValidation';

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()
const { PaymentTypeEnum, SessionTypeEnum } = useEnums()
const { validateTherapyForm } = useTherapyFormValidation()
// SCRUM-153 (TT-7.2a): sourced from the backend's config('currencies.supported') (shared via
// Inertia), not hardcoded -- previously defaulted to the Cedi symbol 'GHȻ', a free-text value
// that would fail the backend's new supported-currency validation unless manually overwritten.
const supportedCurrencies = usePage().props.supportedCurrencies ?? []
// SCRUM-443: in-person is for adults only -- someone under 18 can't switch it on (they can still switch off one
// allowed before the rule; the server refuses turning it on either way).
const inPersonLocked = computed(() => usePage().props.auth.user?.isAdult === false && !therapyForm.allowInPerson)
const defaultCurrency = supportedCurrencies.includes('GHS') ? 'GHS' : (supportedCurrencies[0] ?? '')
const props = defineProps({
    show: {
        default: false,
        type: Boolean
    },
    therapy: {
        default: null,
    }
})

const emits = defineEmits(['successful', 'closeModal'])

const loading = ref(false)
const therapyForm = useForm({
    'name': '',
    'backgroundStory': '',
    'anonymous': false,
    'allowInPerson': false,
    'public': false,
    'sessionType': '',
    'paymentType': '',
    'per': '',
    'amount': 0,
    'inPersonAmount': 0,
    'maxSessions': 0,
    'currency': defaultCurrency,
    'cases': [],
    // SCRUM-501: sent only when changed (changedOfferFields) -- see updateTherapy().
    'openToOffers': false,
    'offersShowStory': false,
})
// SCRUM-501: the offer settings as they were when the form opened, and whether the guardian's block is on (D6/D7).
const initialOffers = ref({ openToOffers: false, offersShowStory: false })
const offersBlocked = computed(() => !!props.therapy?.offersClosedByGuardian)
// Only the client sets these (an administrator editing the therapy can't turn them on -- SCRUM-500 M2).
const showOfferFields = computed(() => props.therapy?.offersViewer === 'client' && offerSwitchesApply({
    isPublic: !!therapyForm.public,
    hasCounsellor: !!props.therapy?.counsellor,
    ended: props.therapy?.status === 'ENDED',
}))
const publicIsLocked = computed(() => publicLocked({ isPublic: !!therapyForm.public, blocked: offersBlocked.value }))
// Review nit 10: a free therapy is public, so "Free" isn't offered while the guardian's block keeps it private.
const paymentTypeOptions = computed(() => publicIsLocked.value ? [PaymentTypeEnum.paid] : [PaymentTypeEnum.free, PaymentTypeEnum.paid])
// A therapy's stored currency can predate the current supported list (e.g. it was set before
// SUPPORTED_CURRENCIES was narrowed, or while the field was still free-text) -- keep it selectable
// in the dropdown instead of silently desyncing the Select from therapyForm.currency, which would
// otherwise surface as a confusing "currency" validation error on an unrelated field update.
const currencyOptions = computed(() => {
    const codes = therapyForm.currency && !supportedCurrencies.includes(therapyForm.currency)
        ? [therapyForm.currency, ...supportedCurrencies]
        : supportedCurrencies

    return codes.map(code => ({ name: code, value: code }))
})

watchEffect(() => {
    if (therapyForm.sessionType == SessionTypeEnum.once && therapyForm.paymentType == PaymentTypeEnum.paid)
        therapyForm.per = 'PER_THERAPY'

    if (therapyForm.sessionType == SessionTypeEnum.once)
        therapyForm.maxSessions = '1'
})
watch(
    () => therapyForm.paymentType,
    () => {
        if (therapyForm.paymentType == PaymentTypeEnum.free) {
            therapyForm.public = true
            therapyForm.amount = ''
            therapyForm.currency = defaultCurrency
            therapyForm.per = ''
        }
    }
)
watch(
    () => props.show,
    () => {
        if (props.show) {
            therapyForm.name = props.therapy.name
            therapyForm.backgroundStory = props.therapy.backgroundStory
            therapyForm.paymentType = props.therapy.paymentType
            therapyForm.sessionType = props.therapy.sessionType
            therapyForm.maxSessions = props.therapy.maxSessions
            therapyForm.public = props.therapy.public
            therapyForm.allowInPerson = props.therapy.allowInPerson
            therapyForm.anonymous = props.therapy.anonymous
            if (props.therapy.paymentData) {
                therapyForm.inPersonAmount = props.therapy.paymentData['inPersonAmount']
                therapyForm.amount = props.therapy.paymentData['amount']
                therapyForm.currency = props.therapy.paymentData['currency']
                therapyForm.per = props.therapy.paymentData['per']
            }
            therapyForm.cases = [...props.therapy.cases.map((c) => c.id)]
            therapyForm.openToOffers = !!props.therapy.openToOffers
            therapyForm.offersShowStory = !!props.therapy.offersShowStory
            initialOffers.value = { openToOffers: therapyForm.openToOffers, offersShowStory: therapyForm.offersShowStory }
        }
    }
)

const computedShowInPersonAmount = computed(() => {
    return therapyForm.allowInPerson && therapyForm.paymentType == PaymentTypeEnum.paid && therapyForm.per == 'PER_SESSION'
})
 
async function updateTherapy() {
    const validationError = validateTherapyForm(therapyForm)
    if (validationError) {
        setFailedAlertData({
            message: validationError,
            time: 10000,
        });
        return
    }

    // SCRUM-500 I2: the offer settings go only when they changed, so an unrelated edit never re-runs their checks.
    therapyForm.transform(({ openToOffers, offersShowStory, ...data }) => ({
        ...data,
        // Review fix 5: and only while the switches are shown (as the create form), never hidden values.
        ...(showOfferFields.value ? changedOfferFields(initialOffers.value, { openToOffers, offersShowStory }) : {}),
    })).patch(route(`therapies.update`, { therapyId: props.therapy.id }), {
        onStart: () => {
            loading.value = true
        },
        onFinish: () => {
            loading.value = false
        },
        // SCRUM-379: Inertia passes the server's errors object here (the refusal reason arrives as
        // `alert`), never an axios response, so the old check always fell through to the generic
        // message. Field errors show beside their fields (therapyForm.errors).
        onError: (errors) => {
            if (errors?.alert) {
                setFailedAlertData({
                    message: errors.alert,
                    time: 10000,
                })
                return
            }

            // SCRUM-517: anything else here is field errors, shown beside their fields.
            setFailedAlertData({
                message: 'There has been a validation error. Please check your form.',
                time: 10000,
            })
        },
        onSuccess: (res) => {
            console.log(res)
            
            setSuccessAlertData({
                message: 'Your therapy has been successfully updated.',
                time: 10000,
            })
            closeModal()
        }
    })
}

function clearData() {
    therapyForm.name = ''
    therapyForm.backgroundStory = ''
    therapyForm.paymentType = ''
    therapyForm.sessionType = ''
    therapyForm.maxSessions = ''
    therapyForm.public = false
    therapyForm.allowInPerson = false
    therapyForm.anonymous = false
    therapyForm.amount = ''
    therapyForm.currency = defaultCurrency
    therapyForm.per = ''
    therapyForm.cases = []
    therapyForm.openToOffers = false
    therapyForm.offersShowStory = false
}

function closeModal() {
    clearData()
    emits('closeModal')
}
</script>

<template>
    <Modal
        :show="show"
        title="Update Individual Therapy"
        @close="closeModal"
    >
        <div class="relative">


            <FormLoader class="mx-auto" :show="loading" :text="`updating therapy`"/>
            <div class="p-4 relative">
                <form 
                    @submit.prevent="updateTherapy"
                >

                    <div v-if="therapy.sessionsHeld"
                        class="my-4 text-sm text-gray-600 w-full tracking-wide"
                    ><strong>Note:</strong> You cannot make changes to payment type and amounts since at least a session has been held. The same applies to session types (ONCE, PERIODIC).</div>
                
                    <div class="px-4 pb-4">
                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-sm text-gray-600 text-start mb-4 font-semibold">This section can be updated any time.</div>
                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="name" value="Name" />

                                <TextInput
                                    id="name"
                                    type="text"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.name"
                                    required
                                    autofocus
                                />
                                
                                <InputError class="mt-2" :message="therapyForm.errors.name" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="backgroundStory" value="Background Story" />

                                <TextBox
                                    id="backgroundStory"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.backgroundStory"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">This gives the potential counsellor a background story to start with.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.backgroundStory" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="remember" v-model:checked="therapyForm.anonymous" />
                                    <span class="ms-2 text-sm text-gray-600">Stay anonymous.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, not even your counsellor will know who you are unless you reveal yourself to him/her.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.anonymous" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="remember" v-model:checked="therapyForm.allowInPerson" :disabled="inPersonLocked" />
                                    <span class="ms-2 text-sm" :class="inPersonLocked ? 'text-gray-400' : 'text-gray-600'">Allow in person sessions.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, counsellor can schedule in-person sessions with you.</div>
                                <p v-if="inPersonLocked" class="mt-2 text-xs text-gray-600">You can't allow in-person sessions: they're for adults (18 and over) only.</p>
                                <InPersonNote :in-person="!!therapyForm.allowInPerson" :anonymous="!!therapyForm.anonymous" :show-adults-only="!inPersonLocked" />
                                <InputError class="mt-2" :message="therapyForm.errors.allowInPerson" />
                            </div>
                        </div>
                        <hr class="my-4">

                        <ProfileCaseSection
                            :addedby="{
                                type: 'User',
                                id: $page.props.auth.user?.id
                            }"
                            :selectedCases="therapy.cases ?? []"
                            @on-data="(data) => {
                                therapyForm.cases = [...data.map((c) => c.id)]
                            }"
                            class="rounded bg-gray-200 shadow-sm"
                        />
                        <hr class="mb-4 -mt-4">

                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-sm text-gray-600 text-start mb-4 font-semibold">You cannot update payment after the first session.</div>
                            <div class="mx-auto max-w-[400px]">
                                <label class="flex items-center" :disabled="therapyForm.paymentType == PaymentTypeEnum.free">
                                    <Checkbox :disabled="therapyForm.paymentType == PaymentTypeEnum.free || publicIsLocked" name="remember" v-model:checked="therapyForm.public" />
                                    <span class="ms-2 text-sm" :class="publicIsLocked ? 'text-gray-400' : 'text-gray-600'">Share to public.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">Free therapies are public. Do not worry about your anonymity. If you check anonymous, you will still stay anonymous even when the therapy is shared to the public.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.public" />
                            </div>

                            <!-- SCRUM-501: open a private therapy to offers from counsellors. -->
                            <div v-if="showOfferFields" class="mt-4 mx-auto max-w-[400px]">
                                <OpenToOffersFields
                                    v-model:open="therapyForm.openToOffers"
                                    v-model:story="therapyForm.offersShowStory"
                                    :blocked="offersBlocked"
                                    :minor="$page.props.auth.user?.isAdult === false"
                                    :open-error="therapyForm.errors.openToOffers"
                                    :story-error="therapyForm.errors.offersShowStory"
                                />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="!therapy.sessionsHeld">
                                <InputLabel for="sessionType" value="Session Type" />

                                <Select
                                    id="sessionType"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.sessionType"
                                    autocomplete="sessionType"
                                    :options="[SessionTypeEnum.once, SessionTypeEnum.periodic]"
                                    :default-option="'select sessionType'"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">For Once, there can be only one session and therapy ends. Otherwise, counsellor can create as many sessions as possible.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.sessionType" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapyForm.sessionType == SessionTypeEnum.periodic && !therapy.sessionsHeld">
                                <InputLabel for="maxSessions" value="Maximum Sessions" />

                                <TextInput
                                    id="maxSessions"
                                    type="number"
                                    class="mt-1 block w-full"
                                    v-model.number="therapyForm.maxSessions"
                                    steps="1"
                                />
                                
                                <InputError class="mt-2" :message="therapyForm.errors.maxSessions" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="paymentType" value="Payment Type" />

                                <Select
                                    id="paymentType"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.paymentType"
                                    autocomplete="paymentType"
                                    :options="paymentTypeOptions"
                                    :default-option="'select payment type'"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">If free is selected, your therapy becomes automatically public. The publicity does not affect your anonymity.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.paymentType" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapyForm.paymentType == PaymentTypeEnum.paid && !therapy.sessionsHeld">
                                <div>
                                    <InputLabel for="per" value="Amount Per" />
                                    <Select
                                        id="per"
                                        class="mt-1 block w-full"
                                        v-model="therapyForm.per"
                                        autocomplete="per"
                                        :options="[{name: 'Therapy', value: 'PER_THERAPY'}, {name: 'Session', value: 'PER_SESSION'}]"
                                        :default-option="'payment per?'"
                                        :disabled="therapyForm.paymentType == PaymentTypeEnum.paid && therapyForm.sessionType == SessionTypeEnum.once"
                                    />

                                    <div class="mt-4 flex items-start gap-2">
                                        <div class="w-[30%] max-w-[100px] shrink-0">
                                            <InputLabel for="currency" value="Currency" />
                                            <Select
                                                id="currency"
                                                class="mt-1 block w-full"
                                                v-model="therapyForm.currency"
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
                                                v-model="therapyForm.amount"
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
                                            v-model="therapyForm.inPersonAmount"
                                        />
                                    </template>
                                </div>

                                <div class="mt-2 text-xs text-gray-500">Payment will automatically be PER THERAPY when session type is ONCE.</div>
                                <div class="mt-2 text-xs text-gray-500" v-if="computedShowInPersonAmount">We recommend that in-person therapies amount should be at least twice that of your online session amount.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.amount" />
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-end mt-4">

                        <PrimaryButton class="ms-4" :busy="loading">
                            update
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