<script setup>
// SCRUM-517: the one individual therapy form, for creating (mode "create": axios to api.therapies.create, the new
// therapy handed to an injected onCreatedNewTherapy) and editing (mode "edit": an Inertia patch to therapies.update,
// which reloads the page's props). Replaces IndividualTherapyFormModal (create) + UpdateIndividualTherapyFormModal.
import { computed, inject, ref, useId, watch, watchEffect } from 'vue';
import TextInput from '@/Components/TextInput.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextBox from '@/Components/TextBox.vue';
import FormLoader from '@/Components/FormLoader.vue';
import Modal from '@/Components/Modal.vue';
import useAlert from "@/Composables/useAlert";
import Alert from "./Alert.vue";
import PrimaryButton from "./PrimaryButton.vue";
import SecondaryButton from "./SecondaryButton.vue";
import Checkbox from "./Checkbox.vue";
import InPersonNote from "./InPersonNote.vue";
import Select from "./Select.vue";
import PreferencePicker from "./PreferencePicker.vue";
import AddPreferenceItemModal from "./AddPreferenceItemModal.vue";
import CounsellorComponent from './CounsellorComponent.vue';
import OpenToOffersFields from './OpenToOffers/OpenToOffersFields.vue';
import { changedOfferFields, offerSwitchesApply, publicLocked } from '@/Support/openToOffers';
import { lockedAfterFirstSession, therapyFormError } from '@/Support/therapyForm';
import { t } from '@/Support/i18n';
// SCRUM-525: Support/therapyForm.js therapyFormError's code, worded (each key literal, so the key checks find them).
const PROBLEMS = {
    name: () => t('therapy_forms.shared.problems.name'),
    payment_details: () => t('therapy_forms.shared.problems.payment_details'),
    free_public: () => t('therapy_forms.shared.problems.free_public'),
    once_per_therapy: () => t('therapy_forms.shared.problems.once_per_therapy'),
    periodic_max: () => t('therapy_forms.shared.problems.periodic_max'),
}
const problemMessage = (code) => PROBLEMS[code]?.() ?? t('therapy_forms.shared.validation')

import { sendForm } from '@/Support/formSubmit';
import { useForm, usePage } from '@inertiajs/vue3';
import useEnums from '@/Composables/useEnums';

const props = defineProps({
    show: {
        default: false,
        type: Boolean
    },
    // 'create' | 'edit'
    mode: {
        type: String,
        default: 'create',
        validator: (value) => ['create', 'edit'].includes(value),
    },
    // create: the counsellor the therapy is being created for, if any.
    counsellor: {
        default: null,
    },
    // edit: the therapy being edited.
    therapy: {
        default: null,
    },
})
const emits = defineEmits(['saved', 'close'])

const editing = props.mode === 'edit'
// SCRUM-602: editing one that was private into a public one -- what was written before becomes readable too.
const switchingToPublic = computed(() => editing && !props.therapy?.public && !!therapyForm.public)
const { PaymentTypeEnum, SessionTypeEnum } = useEnums()
const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()
const { updateNewTherapy } = inject('onCreatedNewTherapy', { updateNewTherapy: null })

// Every field's id (labels point at them); unique per instance, as several forms can be mounted on one page.
const uid = useId()
const fieldId = (name) => `${uid}-${name}`
const formId = fieldId('form')

// SCRUM-153 (TT-7.2a): sourced from the backend's config('currencies.supported') (shared via Inertia), not hardcoded.
const supportedCurrencies = usePage().props.supportedCurrencies ?? []
// SCRUM-564 (SCRUM-561): this one's payments are (or, once paid, will be) simulated -- an existing one says so itself
// (a free one being made paid doesn't yet), and the server's switch covers the rest. Only a hint under the price.
const paymentsSimulated = computed(() => !!props.therapy?.paymentsSimulated || !!usePage().props.paymentsSimulated)
const defaultCurrency = supportedCurrencies.includes('GHS') ? 'GHS' : (supportedCurrencies[0] ?? '')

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
    // create only (an assigned counsellor changes it afterwards: EnsureCanSetStrictPaymentGateAction).
    'strictPaymentGate': false,
    // SCRUM-501: sent only when switched on (create) or changed (edit) -- changedOfferFields().
    'openToOffers': false,
    'offersShowStory': false,
})
// SCRUM-508: the cases, as items for the picker; therapyForm.cases keeps their ids.
const chosenCases = ref([])
const casePicker = ref(null)
const addingCase = ref({ open: false, name: '' })
watch(chosenCases, (cases) => { therapyForm.cases = cases.map((c) => c.id) })

function addedCase(item) {
    casePicker.value?.added(item)
    addingCase.value.open = false
}

// SCRUM-443: in-person is for adults only -- someone under 18 can't switch it on (they can still switch off one
// allowed before the rule; the server refuses turning it on either way).
const inPersonLocked = computed(() => usePage().props.auth.user?.isAdult === false && !therapyForm.allowInPerson)
const locked = computed(() => lockedAfterFirstSession({ editing, sessionsHeld: props.therapy?.sessionsHeld, priceLocked: props.therapy?.priceLocked }))

// SCRUM-501: the offer settings as they were when the form opened, and whether the guardian's block is on (D6/D7).
const initialOffers = ref({ openToOffers: false, offersShowStory: false })
const offersBlocked = computed(() => editing && !!props.therapy?.offersClosedByGuardian)
// Create: a private therapy not being created for a counsellor the client already chose. Edit: only the client sets
// these (an administrator editing the therapy can't turn them on -- SCRUM-500 M2).
const showOfferFields = computed(() => editing
    ? props.therapy?.offersViewer === 'client' && offerSwitchesApply({
        isPublic: !!therapyForm.public,
        hasCounsellor: !!props.therapy?.counsellor,
        ended: props.therapy?.status === 'ENDED',
    })
    : !props.counsellor && offerSwitchesApply({ isPublic: !!therapyForm.public }))
const publicIsLocked = computed(() => publicLocked({ isPublic: !!therapyForm.public, blocked: offersBlocked.value }))
// Review nit 10: a free therapy is public, so "Free" isn't offered while the guardian's block keeps it private.
const paymentTypeOptions = computed(() => {
    const paid = { value: PaymentTypeEnum.paid, name: t('therapy_forms.shared.paid') }

    return publicIsLocked.value ? [paid] : [{ value: PaymentTypeEnum.free, name: t('therapy_forms.shared.free') }, paid]
})
// A therapy's stored currency can predate the current supported list -- keep it selectable instead of silently
// desyncing the Select from the form, which would surface as a confusing "currency" error on an unrelated update.
const currencyOptions = computed(() => {
    const codes = therapyForm.currency && !supportedCurrencies.includes(therapyForm.currency)
        ? [therapyForm.currency, ...supportedCurrencies]
        : supportedCurrencies

    return codes.map(code => ({ name: code, value: code }))
})
const computedShowInPersonAmount = computed(() => {
    return therapyForm.allowInPerson && therapyForm.paymentType == PaymentTypeEnum.paid && therapyForm.per == 'PER_SESSION'
})
const computedMessage = computed(() => {
    const user = usePage().props.auth.user

    if (user.emailVerifiedAt && user.dob) return ''

    if (!user.emailVerifiedAt && user.dob) return t('therapy_forms.individual.needs_email')

    if (user.emailVerifiedAt && !user.dob) return t('therapy_forms.individual.needs_dob')

    return t('therapy_forms.individual.needs_both')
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
            therapyForm.strictPaymentGate = false
        }
    }
)
watch(
    () => props.show,
    () => {
        if (props.show && editing) fillFromTherapy()
    }
)

function fillFromTherapy() {
    const therapy = props.therapy

    therapyForm.name = therapy.name
    therapyForm.backgroundStory = therapy.backgroundStory
    therapyForm.paymentType = therapy.paymentType
    therapyForm.sessionType = therapy.sessionType
    therapyForm.maxSessions = therapy.maxSessions
    therapyForm.public = therapy.public
    therapyForm.allowInPerson = therapy.allowInPerson
    therapyForm.anonymous = therapy.anonymous
    if (therapy.paymentData) {
        therapyForm.inPersonAmount = therapy.paymentData['inPersonAmount']
        therapyForm.amount = therapy.paymentData['amount']
        therapyForm.currency = therapy.paymentData['currency']
        therapyForm.per = therapy.paymentData['per']
    }
    chosenCases.value = [...(therapy.cases ?? [])]
    therapyForm.openToOffers = !!therapy.openToOffers
    therapyForm.offersShowStory = !!therapy.offersShowStory
    initialOffers.value = { openToOffers: therapyForm.openToOffers, offersShowStory: therapyForm.offersShowStory }
}

function submit() {
    const validationError = therapyFormError(therapyForm)
    if (validationError) {
        setFailedAlertData({
            message: problemMessage(validationError),
            time: 10000,
        });
        return
    }

    if (editing) updateTherapy()
    else createTherapy()
}

async function createTherapy() {
    if (therapyForm.paymentType == PaymentTypeEnum.paid && therapyForm.per == 'PER_SESSION' && !therapyForm.inPersonAmount)
        therapyForm.inPersonAmount = therapyForm.amount

    const { openToOffers, offersShowStory, ...data } = therapyForm.data()

    const result = await sendForm(therapyForm, () => axios.post(route(`api.therapies.create`), {
        ...data,
        counsellorId: props.counsellor?.id ?? '',
        ...(showOfferFields.value ? changedOfferFields(null, { openToOffers, offersShowStory }) : {}),
        public: therapyForm.public ? 1 : 0,
        allowInPerson: therapyForm.allowInPerson ? 1 : 0,
        anonymous: therapyForm.anonymous ? 1 : 0,
    }))

    if (result.ok) {
        setSuccessAlertData({
            message: t('therapy_forms.individual.created'),
            time: 10000,
        })

        if (updateNewTherapy)
            updateNewTherapy(result.response.data.therapy)
        emits('saved', result.response.data.therapy)
        closeModal()
        return
    }

    setFailedAlertData({
        message: result.invalid ? t('therapy_forms.shared.validation') : (result.message ?? t('common.errors.try_later')),
        time: 10000,
    })
}

function updateTherapy() {
    // SCRUM-500 I2: the offer settings go only when they changed, so an unrelated edit never re-runs their checks;
    // and only while the switches are shown (review fix 5). strictPaymentGate has its own route once created.
    therapyForm.transform(({ openToOffers, offersShowStory, strictPaymentGate, ...data }) => ({
        ...data,
        ...(showOfferFields.value ? changedOfferFields(initialOffers.value, { openToOffers, offersShowStory }) : {}),
    })).patch(route(`therapies.update`, { therapyId: props.therapy.id }), {
        // SCRUM-379: Inertia passes the server's errors object here (a refusal arrives as `alert`); field errors
        // show beside their fields (therapyForm.errors).
        onError: (errors) => {
            setFailedAlertData({
                message: errors?.alert ?? t('therapy_forms.shared.validation'),
                time: 10000,
            })
        },
        onSuccess: () => {
            setSuccessAlertData({
                message: t('therapy_forms.shared.updated'),
                time: 10000,
            })
            emits('saved')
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
    therapyForm.inPersonAmount = 0
    therapyForm.currency = defaultCurrency
    therapyForm.per = ''
    chosenCases.value = []
    therapyForm.strictPaymentGate = false
    therapyForm.openToOffers = false
    therapyForm.offersShowStory = false
    therapyForm.clearErrors()
}

function closeModal() {
    clearData()
    emits('close')
}
</script>

<template>
    <Modal
        :show="show"
        :title="editing ? t('therapy_forms.individual.edit_title') : t('therapy_forms.individual.create_title')"
        @close="closeModal"
    >
        <div class="relative">
            <div v-if="!editing" class="p-4 w-full mt-2 mb-4">
                <div v-if="computedMessage" class="mt-3 text-sm text-gray-600">{{ computedMessage }}</div>
                <div
                    v-if="(!$page.props.auth.user?.isAdult || !$page.props.auth.user?.dob) && !$page.props.auth.user?.isWard"
                    class="mt-3 text-sm text-gray-600"
                >{{ t('therapy_forms.individual.needs_guardian') }}</div>
                <hr>
            </div>

            <FormLoader class="mx-auto" :show="therapyForm.processing" :text="editing ? t('therapy_forms.individual.updating') : t('therapy_forms.individual.creating')"/>
            <div class="p-4 relative">
                <form :id="formId" @submit.prevent="submit">
                    <div v-if="locked.paymentDetails"
                        class="my-4 text-sm text-gray-600 w-full tracking-wide"
                    ><strong>{{ t('therapy_forms.shared.locked_note') }}</strong> {{ locked.sessionType ? t('therapy_forms.shared.locked') : t('therapy_forms.shared.price_locked') }}</div>

                    <div class="sm:px-4 pb-4">
                        <template v-if="!editing && counsellor">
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
                            <div class="text-sm text-gray-600 text-start mb-4 font-semibold">{{ t('therapy_forms.shared.any_time') }}</div>
                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('name')" :value="t('therapy_forms.shared.name')" />

                                <TextInput
                                    :id="fieldId('name')"
                                    type="text"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.name"
                                    required
                                    autofocus
                                />

                                <InputError class="mt-2" :message="therapyForm.errors.name" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('backgroundStory')" :value="t('therapy_forms.individual.background')" />

                                <TextBox
                                    :id="fieldId('backgroundStory')"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.backgroundStory"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">{{ t('therapy_forms.individual.background_help') }}</div>
                                <InputError class="mt-2" :message="therapyForm.errors.backgroundStory" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="anonymous" v-model:checked="therapyForm.anonymous" />
                                    <span class="ms-2 text-sm text-gray-600">{{ t('therapy_forms.shared.anonymous') }}</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">{{ t('therapy_forms.individual.anonymous_help') }}</div>
                                <InputError class="mt-2" :message="therapyForm.errors.anonymous" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="allowInPerson" v-model:checked="therapyForm.allowInPerson" :disabled="inPersonLocked" />
                                    <span class="ms-2 text-sm" :class="inPersonLocked ? 'text-gray-400' : 'text-gray-600'">{{ t('therapy_forms.shared.in_person') }}</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">{{ t('therapy_forms.individual.in_person_help') }}</div>
                                <p v-if="inPersonLocked" class="mt-2 text-xs text-gray-600">{{ t('therapy_forms.shared.in_person_adults') }}</p>
                                <InPersonNote :in-person="!!therapyForm.allowInPerson" :anonymous="!!therapyForm.anonymous" :show-adults-only="!inPersonLocked" />
                                <InputError class="mt-2" :message="therapyForm.errors.allowInPerson" />
                            </div>
                        </div>
                        <hr class="my-4">

                        <section class="p-4 rounded bg-gray-200 shadow-sm" :aria-labelledby="fieldId('cases')">
                            <h3 :id="fieldId('cases')" class="text-base font-semibold text-gray-800">{{ t('therapy_forms.shared.cases') }}</h3>
                            <p class="mt-1 mb-3 text-sm text-gray-600">{{ t('therapy_forms.individual.cases_help') }}</p>
                            <PreferencePicker
                                v-if="show"
                                ref="casePicker"
                                v-model="chosenCases"
                                kind="cases"
                                can-add
                                @add="(name) => addingCase = { open: true, name }"
                            />
                            <InputError class="mt-2" :message="therapyForm.errors.cases" />
                        </section>
                        <hr class="my-4">

                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-sm text-gray-600 text-start mb-4 font-semibold">{{ t('therapy_forms.shared.payment_section') }}</div>
                            <div class="mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox :disabled="therapyForm.paymentType == PaymentTypeEnum.free || publicIsLocked" name="public" v-model:checked="therapyForm.public" />
                                    <span class="ms-2 text-sm" :class="publicIsLocked ? 'text-gray-400' : 'text-gray-600'">{{ t('therapy_forms.shared.public') }}</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">{{ t('therapy_forms.shared.public_help') }}</div>
                                <InputError class="mt-2" :message="therapyForm.errors.public" />
                                <!-- SCRUM-602: who can read a public one, and how its people are shown to them. -->
                                <div v-if="therapyForm.public" role="note" class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                                    <p class="font-semibold">{{ t('therapy_forms.shared.public_notice_title') }}</p>
                                    <p class="mt-1">{{ t('therapy_forms.shared.public_notice') }}</p>
                                    <p class="mt-1">{{ t('therapy_forms.shared.public_notice_comments') }}</p>
                                    <p v-if="switchingToPublic" class="mt-1">{{ t('therapy_forms.shared.public_notice_switch') }}</p>
                                    <p v-if="!therapyForm.anonymous" class="mt-1">{{ t('therapy_forms.individual.public_anonymous') }}</p>
                                </div>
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

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="!locked.sessionType">
                                <InputLabel :for="fieldId('sessionType')" :value="t('therapy_forms.shared.session_type')" />

                                <Select
                                    :id="fieldId('sessionType')"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.sessionType"
                                    :options="[{ value: SessionTypeEnum.once, name: t('therapy_forms.shared.once') }, { value: SessionTypeEnum.periodic, name: t('therapy_forms.shared.periodic') }]"
                                    :default-option="t('therapy_forms.shared.session_type_choose')"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">{{ t('therapy_forms.shared.session_type_help') }}</div>
                                <InputError class="mt-2" :message="therapyForm.errors.sessionType" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapyForm.sessionType == SessionTypeEnum.periodic && !locked.maxSessions">
                                <InputLabel :for="fieldId('maxSessions')" :value="t('therapy_forms.shared.max_sessions')" />

                                <TextInput
                                    :id="fieldId('maxSessions')"
                                    type="number"
                                    class="mt-1 block w-full"
                                    v-model.number="therapyForm.maxSessions"
                                    step="1"
                                />

                                <InputError class="mt-2" :message="therapyForm.errors.maxSessions" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('paymentType')" :value="t('therapy_forms.shared.payment_type')" />

                                <Select
                                    :id="fieldId('paymentType')"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.paymentType"
                                    :options="paymentTypeOptions"
                                    :default-option="t('therapy_forms.shared.payment_type_choose')"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">{{ t('therapy_forms.shared.payment_type_help') }}</div>
                                <InputError class="mt-2" :message="therapyForm.errors.paymentType" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapyForm.paymentType == PaymentTypeEnum.paid && !locked.paymentDetails">
                                <InputLabel :for="fieldId('per')" :value="t('therapy_forms.shared.per')" />
                                <Select
                                    :id="fieldId('per')"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.per"
                                    :options="[{ name: t('therapy_forms.shared.per_therapy'), value: 'PER_THERAPY' }, { name: t('therapy_forms.shared.per_session'), value: 'PER_SESSION' }]"
                                    :default-option="t('therapy_forms.shared.per_choose')"
                                    :disabled="therapyForm.paymentType == PaymentTypeEnum.paid && therapyForm.sessionType == SessionTypeEnum.once"
                                />
                                <div class="mt-2 text-xs text-gray-500">{{ t('therapy_forms.shared.per_help') }}</div>
                                <InputError class="mt-2" :message="therapyForm.errors.per" />

                                <div class="mt-4 flex items-start gap-2">
                                    <div class="w-[30%] max-w-[100px] shrink-0">
                                        <InputLabel :for="fieldId('currency')" :value="t('therapy_forms.shared.currency')" />
                                        <Select
                                            :id="fieldId('currency')"
                                            class="mt-1 block w-full"
                                            v-model="therapyForm.currency"
                                            :options="currencyOptions"
                                            :default-option="t('therapy_forms.shared.currency_choose')"
                                            required
                                        />
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <InputLabel :for="fieldId('amount')" :value="t('therapy_forms.shared.amount')" />
                                        <MoneyInput
                                            :id="fieldId('amount')"
                                            class="mt-1 block w-full"
                                            v-model="therapyForm.amount"
                                            required
                                        />
                                    </div>
                                </div>
                                <InputError class="mt-2" :message="therapyForm.errors.currency" />
                                <InputError class="mt-2" :message="therapyForm.errors.amount" />
                                <p v-if="paymentsSimulated" class="mt-2 text-xs text-violet-900">{{ t('payments.simulated.form_hint') }}</p>

                                <template v-if="computedShowInPersonAmount">
                                    <InputLabel class="mt-4" :for="fieldId('inPersonAmount')" :value="t('therapy_forms.shared.in_person_amount')" />
                                    <MoneyInput
                                        :id="fieldId('inPersonAmount')"
                                        class="mt-1 block w-full"
                                        v-model="therapyForm.inPersonAmount"
                                        :required="!editing"
                                    />
                                    <div class="mt-2 text-xs text-gray-500">{{ t('therapy_forms.shared.in_person_amount_help') }}</div>
                                    <InputError class="mt-2" :message="therapyForm.errors.inPersonAmount" />
                                </template>
                            </div>

                            <!-- SCRUM-221/TT-7.5a: initial value only -- once a counsellor is assigned, only they (or an
                                 admin) can change this (EnsureCanSetStrictPaymentGateAction), from the therapy page. -->
                            <div class="mt-4 mx-auto max-w-[400px]" v-if="!editing && therapyForm.paymentType == PaymentTypeEnum.paid">
                                <label class="flex items-center">
                                    <Checkbox name="strictPaymentGate" v-model:checked="therapyForm.strictPaymentGate" />
                                    <span class="ms-2 text-sm text-gray-600">{{ t('therapy_forms.individual.strict_gate') }}</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">{{ t('therapy_forms.individual.strict_gate_help') }}</div>
                                <InputError class="mt-2" :message="therapyForm.errors.strictPaymentGate" />
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <template #footer>
            <SecondaryButton @click="closeModal">{{ t('therapy_forms.shared.cancel') }}</SecondaryButton>
            <PrimaryButton type="submit" :form="formId" :busy="therapyForm.processing">
                {{ editing ? t('therapy_forms.shared.update') : t('therapy_forms.shared.create') }}
            </PrimaryButton>
        </template>
    </Modal>

    <AddPreferenceItemModal
        :show="addingCase.open"
        kind="cases"
        :initial-name="addingCase.name"
        @close="addingCase.open = false"
        @added="addedCase"
    />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
