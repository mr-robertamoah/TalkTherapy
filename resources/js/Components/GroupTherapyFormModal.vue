<script setup>
// SCRUM-517: the one group therapy form, for creating (mode "create": axios to group.therapies.create, the new group
// emitted as `saved` and handed to an injected onCreatedNewGroupTherapy) and editing (mode "edit": an Inertia
// patch to group.therapies.update, which reloads the page's props). Replaces GroupTherapyFormModal (create) +
// UpdateGroupTherapyFormModal.
import { computed, inject, ref, useId, watch, watchEffect } from 'vue';
import TextInput from '@/Components/TextInput.vue';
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
import useLoader from '@/Composables/useLoader';
import CounsellorComponent from './CounsellorComponent.vue';
import { lockedAfterFirstSession, therapyFormError } from '@/Support/therapyForm';
import { sendForm, VALIDATION_ALERT } from '@/Support/formSubmit';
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
    // edit: the group therapy being edited.
    therapy: {
        default: null,
    },
})
const emits = defineEmits(['saved', 'close'])

const editing = props.mode === 'edit'
const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()
const { PaymentTypeEnum, SessionTypeEnum } = useEnums()
const { loader, hideLoader, showLoader } = useLoader()
const { updateNewGroupTherapy } = inject('onCreatedNewGroupTherapy', { updateNewGroupTherapy: null })

// Every field's id (labels point at them); unique per instance, as several forms can be mounted on one page.
const uid = useId()
const fieldId = (name) => `${uid}-${name}`
const formId = fieldId('form')

// SCRUM-153 (TT-7.2a): sourced from the backend's config('currencies.supported') (shared via Inertia), not hardcoded.
const supportedCurrencies = usePage().props.supportedCurrencies ?? []
const defaultCurrency = supportedCurrencies.includes('GHS') ? 'GHS' : (supportedCurrencies[0] ?? '')
const counsellors = ref({ data: [], page: 1, selected: [] });
const counsellorSearch = ref("");

// Fields only a new group sets: once a counsellor is assigned, only an active counsellor (or an admin) changes them,
// from the therapy page (EnsureCanSetGroupTherapyPaymentGateAction) -- never sent by an edit.
const CREATE_ONLY = ['strictPaymentGate', 'allowFreeHistoricalAccess']

const therapyForm = useForm({
    'name': '',
    'about': '',
    'anonymous': false,
    'allowInPerson': false,
    'public': false,
    'sessionType': '',
    'paymentType': '',
    'per': '',
    'amount': '',
    'inPersonAmount': '',
    'maxSessions': '',
    'counsellorId': '',
    'currency': defaultCurrency,
    'cases': [],
    'counsellorIds': [],
    'maxUsers': '',
    'maxCounsellors': '',
    'allowAnyone': false,
    'shareEqually': false,
    'asCounsellor': false,
    'sharePercentage': '',
    'strictPaymentGate': false,
    'allowFreeHistoricalAccess': true,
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

// SCRUM-443: in-person is for adults only (QA: the group form let a minor tick it, and the server then refused).
const inPersonLocked = computed(() => usePage().props.auth.user?.isAdult === false && !therapyForm.allowInPerson)
const locked = computed(() => lockedAfterFirstSession({ editing, sessionsHeld: props.therapy?.sessionsHeld }))
// A group's stored currency can predate the current supported list -- keep it selectable instead of silently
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
            therapyForm.allowFreeHistoricalAccess = true
        }
    }
)
watch(
    () => props.show,
    () => {
        if (props.show && editing) fillFromTherapy()
    }
)
watch(
    () => counsellorSearch.value?.length,
    () => {
        if (counsellorSearch.value?.length) debouncedGetCounsellors();
    }
);

function fillFromTherapy() {
    const therapy = props.therapy

    therapyForm.name = therapy.name
    therapyForm.about = therapy.about
    therapyForm.paymentType = therapy.paymentType
    therapyForm.sessionType = therapy.sessionType
    therapyForm.maxSessions = therapy.maxSessions
    therapyForm.maxUsers = therapy.maxUsers
    therapyForm.maxCounsellors = therapy.maxCounsellors
    // SCRUM-380: booleans the resource may leave out arrive as undefined, which the Checkbox's `checked` prop rejects.
    therapyForm.allowAnyone = !!therapy.allowAnyone
    therapyForm.public = !!therapy.public
    therapyForm.allowInPerson = !!therapy.allowInPerson
    therapyForm.anonymous = !!therapy.anonymous
    if (therapy.paymentData) {
        therapyForm.inPersonAmount = therapy.paymentData['inPersonAmount']
        therapyForm.amount = therapy.paymentData['amount']
        therapyForm.currency = therapy.paymentData['currency']
        therapyForm.per = therapy.paymentData['per']
        therapyForm.shareEqually = !!therapy.paymentData['shareEqually']
        therapyForm.sharePercentage = therapy.paymentData['sharePercentage']
    }
    chosenCases.value = [...(therapy.cases ?? [])]
}

const debouncedGetCounsellors = _.debounce(() => {
    counsellors.value.page = 1;
    getCounsellors();
}, 500);

async function getCounsellors() {
    if (!counsellors.value.page) return;

    showLoader("counsellors");
    await axios
        .get(
            route("api.counsellors", {
                page: counsellors.value.page,
                name: counsellorSearch.value,
            })
        )
        .then((res) => {
            if (counsellors.value.page == 1) counsellors.value.data = [];

            counsellors.value.data = [...counsellors.value.data, ...res.data.data];

            if (res.data.links.next) counsellors.value.page = counsellors.value.page + 1;
            else counsellors.value.page = 0;
        })
        .catch((err) => {
            console.log(err);
        })
        .finally(() => {
            hideLoader();
        });
}

function selectCounsellor(counsellor) {
    if (counsellors.value.selected.find((c) => c.id == counsellor.id)) return

    counsellors.value.selected.push(counsellor)
}

function removeCounsellor(counsellor) {
    const selectedIdx = counsellors.value.selected.findIndex((c) => c.id == counsellor.id)

    if (selectedIdx <= -1) return

    counsellors.value.selected.splice(selectedIdx, 1)
}

function submit() {
    const validationError = therapyFormError(therapyForm)
    if (validationError) {
        setFailedAlertData({
            message: validationError,
            time: 10000,
        });
        return
    }

    if (counsellors.value.selected.length)
        therapyForm.counsellorIds = counsellors.value.selected.map((c) => c.id)

    if (editing) updateTherapy()
    else createTherapy()
}

async function createTherapy() {
    if (therapyForm.asCounsellor)
        therapyForm.counsellorId = usePage().props.auth.user?.counsellor?.id

    // As the individual form does: the in-person amount the server requires here (CreateGroupTherapyRequest) is the
    // online amount unless one was given.
    if (therapyForm.paymentType == PaymentTypeEnum.paid && therapyForm.per == 'PER_SESSION' && !therapyForm.inPersonAmount)
        therapyForm.inPersonAmount = therapyForm.amount

    const { asCounsellor, ...data } = therapyForm.data()

    const result = await sendForm(therapyForm, () => axios.post(route(`group.therapies.create`), {
        ...data,
        public: therapyForm.public ? 1 : 0,
        allowInPerson: therapyForm.allowInPerson ? 1 : 0,
        anonymous: therapyForm.anonymous ? 1 : 0,
        allowAnyone: therapyForm.allowAnyone ? 1 : 0,
    }))

    if (result.ok) {
        const groupTherapy = result.response.data.groupTherapy

        setSuccessAlertData({
            message: 'Your therapy has been created successfully. Visit Therapies page if you are already not there.',
            time: 10000
        })
        emits('saved', groupTherapy)

        if (updateNewGroupTherapy)
            updateNewGroupTherapy(groupTherapy)

        closeModal()
        return
    }

    setFailedAlertData({
        message: result.invalid ? VALIDATION_ALERT : (result.message ?? 'Something unfortunate happened. Please try again later.'),
        time: 10000,
    })
}

function updateTherapy() {
    therapyForm.transform((data) => Object.fromEntries(
        Object.entries(data).filter(([key]) => !CREATE_ONLY.includes(key))
    )).patch(route(`group.therapies.update`, { groupTherapyId: props.therapy.id }), {
        // SCRUM-379: Inertia passes the server's errors object here (a refusal arrives as `alert`); field errors
        // show beside their fields (therapyForm.errors).
        onError: (errors) => {
            setFailedAlertData({
                message: errors?.alert ?? VALIDATION_ALERT,
                time: 10000,
            })
        },
        onSuccess: () => {
            setSuccessAlertData({
                message: 'Your therapy has been successfully updated.',
                time: 10000,
            })
            emits('saved')
            closeModal()
        }
    })
}

function clearData() {
    therapyForm.name = ''
    therapyForm.about = ''
    therapyForm.paymentType = ''
    therapyForm.sessionType = ''
    therapyForm.maxSessions = ''
    therapyForm.maxCounsellors = ''
    therapyForm.counsellorId = ''
    therapyForm.maxUsers = ''
    therapyForm.allowAnyone = false
    therapyForm.public = false
    therapyForm.allowInPerson = false
    therapyForm.anonymous = false
    therapyForm.asCounsellor = false
    therapyForm.shareEqually = false
    therapyForm.sharePercentage = ''
    therapyForm.amount = ''
    therapyForm.inPersonAmount = ''
    therapyForm.currency = defaultCurrency
    therapyForm.per = ''
    chosenCases.value = []
    therapyForm.counsellorIds = []
    therapyForm.strictPaymentGate = false
    therapyForm.allowFreeHistoricalAccess = true
    therapyForm.clearErrors()
    counsellors.value.selected = []
    counsellorSearch.value = ''
}

function closeModal() {
    clearData()
    emits('close')
}
</script>

<template>
    <Modal
        :show="show"
        :title="editing ? 'Update Group Therapy' : 'Create Group Therapy'"
        @close="closeModal"
    >
        <div class="relative">
            <FormLoader class="mx-auto" :show="therapyForm.processing" :text="editing ? 'updating group therapy' : 'creating group therapy'"/>
            <div class="p-4 relative">
                <form :id="formId" @submit.prevent="submit">
                    <div v-if="locked.paymentDetails"
                        class="my-4 text-sm text-gray-600 w-full tracking-wide"
                    ><strong>Note:</strong> You cannot make changes to payment type and amounts since at least a session has been held. The same applies to session types (ONCE, PERIODIC).</div>

                    <div class="sm:px-4 pb-4">
                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-sm text-gray-600 text-start mb-4 font-semibold">This section can be updated any time.</div>
                            <div class="mt-4 mx-auto max-w-[400px]" v-if="!editing && $page.props.auth.user?.counsellor">
                                <label class="flex items-center">
                                    <Checkbox name="asCounsellor" v-model:checked="therapyForm.asCounsellor" />
                                    <span class="ms-2 text-sm text-gray-600">Create as Counsellor.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, you will be creating the therapy as a counsellor and not a user.</div>
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('name')" value="Name" />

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
                                <InputLabel :for="fieldId('about')" value="About" />

                                <TextBox
                                    :id="fieldId('about')"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.about"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">This gives the potential counsellor and user a background story to start with.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.about" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="anonymous" v-model:checked="therapyForm.anonymous" />
                                    <span class="ms-2 text-sm text-gray-600">Stay anonymous.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, users will be anonymous by default, unless they choose not to be so when joining.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.anonymous" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="allowInPerson" v-model:checked="therapyForm.allowInPerson" :disabled="inPersonLocked" />
                                    <span class="ms-2 text-sm" :class="inPersonLocked ? 'text-gray-400' : 'text-gray-600'">Allow in person sessions.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, counsellors can schedule in-person sessions with you.</div>
                                <p v-if="inPersonLocked" class="mt-2 text-xs text-gray-600">You can't allow in-person sessions: they're for adults (18 and over) only.</p>
                                <InPersonNote :in-person="!!therapyForm.allowInPerson" :anonymous="!!therapyForm.anonymous" :show-adults-only="!inPersonLocked" />
                                <InputError class="mt-2" :message="therapyForm.errors.allowInPerson" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="allowAnyone" v-model:checked="therapyForm.allowAnyone" />
                                    <span class="ms-2 text-sm text-gray-600">Allow anyone to join.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, users can join without sending a requests.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.allowAnyone" />
                            </div>
                        </div>
                        <hr class="my-4">

                        <section class="p-4 rounded bg-gray-200 shadow-sm" :aria-labelledby="fieldId('cases')">
                            <h3 :id="fieldId('cases')" class="text-base font-semibold text-gray-800">Cases</h3>
                            <p class="mt-1 mb-3 text-sm text-gray-600">Choose the cases this group therapy is about.</p>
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

                        <div class="p-4 rounded bg-gray-200 shadow-sm min-h-[100px]">
                            <InputLabel :for="fieldId('counsellorSearch')" class="mt-2 mb-1 !text-lg !text-gray-600" value="Counsellor Search" />
                            <div
                                v-if="loader.show && loader.type == 'counsellors'"
                                class="text-center text-sm w-full my-4 text-green-800 bg-green-100"
                            >
                                getting counsellors
                            </div>
                            <div class="text-left text-sm mb-2 text-gray-600">
                                Type name or username of counsellor in order to search. Then double click counsellor
                                to select counsellor. Selected counsellors will be sent a request to join therapy.
                            </div>
                            <div class="w-full flex justify-center items-center my-4">
                                <TextInput
                                    :id="fieldId('counsellorSearch')"
                                    v-model="counsellorSearch"
                                    class="w-full sm:w-[90%]"
                                    type="text"
                                    placeholder="search for counsellor"
                                />
                            </div>
                            <div
                                class="p-2 flex justify-start gap-3 items-center overflow-hidden overflow-x-auto my-2"
                            >
                                <template v-if="counsellors.data?.length">
                                    <CounsellorComponent
                                        v-for="counsellor in counsellors.data"
                                        :counsellor="counsellor"
                                        :has-view="false"
                                        :key="counsellor.id"
                                        class="min-w-[30%] max-w-fit shrink-0 shadow shadow-slate-300 bg-slate-50"
                                        :use-minimal="true"
                                        @dblclick="() => selectCounsellor(counsellor)"
                                    >
                                    </CounsellorComponent>

                                    <button
                                        type="button"
                                        title="get more counsellors"
                                        @click="getCounsellors"
                                        v-if="counsellors.page"
                                        class="p-2 text-gray-600 font-bold"
                                    >
                                        ...
                                    </button>
                                </template>
                            </div>
                            <div
                                class="p-2 flex justify-start gap-3 items-center overflow-hidden overflow-x-auto my-2"
                            >
                                <template v-if="counsellors.selected?.length">
                                    <CounsellorComponent
                                        v-for="counsellor in counsellors.selected"
                                        :counsellor="counsellor"
                                        :has-view="false"
                                        :white-text="true"
                                        :key="counsellor.id"
                                        class="min-w-[30%] max-w-fit shrink-0 shadow shadow-slate-300 bg-slate-600 text-slate-50"
                                        :use-minimal="true"
                                        @dblclick="() => removeCounsellor(counsellor)"
                                    >
                                    </CounsellorComponent>
                                </template>
                                <div v-else class="w-full text-center text-sm text-gray-600">
                                    no counsellors selected
                                </div>
                            </div>
                            <InputError class="mt-2" :message="therapyForm.errors.counsellorIds" />
                        </div>
                        <hr class="my-4">

                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-sm text-gray-600 text-start mb-4 font-semibold">You cannot update payment after the first session.</div>
                            <div class="mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox :disabled="therapyForm.paymentType == PaymentTypeEnum.free" name="public" v-model:checked="therapyForm.public" />
                                    <span class="ms-2 text-sm text-gray-600">Share to public.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">Free therapies are public. Do not worry about your anonymity. If you check anonymous, you will still stay anonymous even when the therapy is shared to the public.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.public" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="!locked.sessionType">
                                <InputLabel :for="fieldId('sessionType')" value="Session Type" />

                                <Select
                                    :id="fieldId('sessionType')"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.sessionType"
                                    :options="[SessionTypeEnum.once, SessionTypeEnum.periodic]"
                                    :default-option="'select sessionType'"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">For Once, there can be only one session and therapy ends. Otherwise, counsellor can create as many sessions as possible.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.sessionType" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapyForm.sessionType == SessionTypeEnum.periodic && !locked.maxSessions">
                                <InputLabel :for="fieldId('maxSessions')" value="Maximum Sessions" />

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
                                <InputLabel :for="fieldId('maxUsers')" value="Maximum Users" />

                                <TextInput
                                    :id="fieldId('maxUsers')"
                                    type="number"
                                    class="mt-1 block w-full"
                                    v-model.number="therapyForm.maxUsers"
                                    step="1"
                                />

                                <div class="mt-2 text-xs text-gray-500">This is the maximum number of users that can join the group therapy.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.maxUsers" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('maxCounsellors')" value="Maximum Counsellors" />

                                <TextInput
                                    :id="fieldId('maxCounsellors')"
                                    type="number"
                                    class="mt-1 block w-full"
                                    v-model.number="therapyForm.maxCounsellors"
                                    step="1"
                                />

                                <div class="mt-2 text-xs text-gray-500">This is the maximum number of counsellors that can join the group therapy.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.maxCounsellors" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('paymentType')" value="Payment Type" />

                                <Select
                                    :id="fieldId('paymentType')"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.paymentType"
                                    :options="[PaymentTypeEnum.free, PaymentTypeEnum.paid]"
                                    :default-option="'select payment type'"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">If free is selected, your therapy becomes automatically public. The publicity does not affect your anonymity.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.paymentType" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapyForm.paymentType == PaymentTypeEnum.paid && !locked.paymentDetails">
                                <InputLabel :for="fieldId('per')" value="Amount Per" />
                                <Select
                                    :id="fieldId('per')"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.per"
                                    :options="[{name: 'Therapy', value: 'PER_THERAPY'}, {name: 'Session', value: 'PER_SESSION'}]"
                                    :default-option="'payment per?'"
                                    :disabled="therapyForm.paymentType == PaymentTypeEnum.paid && therapyForm.sessionType == SessionTypeEnum.once"
                                />
                                <div class="mt-2 text-xs text-gray-500">Payment will automatically be PER THERAPY when session type is ONCE.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.per" />

                                <div class="mt-4 flex items-start gap-2">
                                    <div class="w-[30%] max-w-[100px] shrink-0">
                                        <InputLabel :for="fieldId('currency')" value="Currency" />
                                        <Select
                                            :id="fieldId('currency')"
                                            class="mt-1 block w-full"
                                            v-model="therapyForm.currency"
                                            :options="currencyOptions"
                                            :default-option="'currency'"
                                            required
                                        />
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <InputLabel :for="fieldId('amount')" value="Amount" />
                                        <TextInput
                                            :id="fieldId('amount')"
                                            type="number"
                                            class="mt-1 block w-full"
                                            v-model="therapyForm.amount"
                                            required
                                        />
                                    </div>
                                </div>
                                <InputError class="mt-2" :message="therapyForm.errors.currency" />
                                <InputError class="mt-2" :message="therapyForm.errors.amount" />

                                <template v-if="computedShowInPersonAmount">
                                    <InputLabel class="mt-4" :for="fieldId('inPersonAmount')" value="In-person Amount" />
                                    <TextInput
                                        :id="fieldId('inPersonAmount')"
                                        type="number"
                                        class="mt-1 block w-full"
                                        v-model="therapyForm.inPersonAmount"
                                    />
                                    <div class="mt-2 text-xs text-gray-500">We recommend that in-person therapies amount should be at least twice that of your online session amount.</div>
                                    <InputError class="mt-2" :message="therapyForm.errors.inPersonAmount" />
                                </template>
                            </div>

                            <template v-if="!editing && therapyForm.paymentType == PaymentTypeEnum.paid">
                                <!-- TT-7.5b-b5/SCRUM-269: initial values only. Once an active counsellor is assigned, only
                                     they (or an admin) can change either setting (EnsureCanSetGroupTherapyPaymentGateAction). -->
                                <div class="mt-4 mx-auto max-w-[400px]">
                                    <label class="flex items-center">
                                        <Checkbox name="strictPaymentGate" v-model:checked="therapyForm.strictPaymentGate" />
                                        <span class="ms-2 text-sm text-gray-600">Require payment before a member can access this group.</span>
                                    </label>
                                    <div class="mt-2 text-xs text-gray-500">Once a counsellor is assigned, only an active counsellor can change this setting.</div>
                                    <InputError class="mt-2" :message="therapyForm.errors.strictPaymentGate" />

                                    <label class="flex items-center mt-4">
                                        <Checkbox name="allowFreeHistoricalAccess" v-model:checked="therapyForm.allowFreeHistoricalAccess" />
                                        <span class="ms-2 text-sm text-gray-600">Let new joiners see content posted before they joined for free.</span>
                                    </label>
                                    <div class="mt-2 text-xs text-gray-500">When on (default), a member who joins after payment is required can still see resources posted before they joined -- only new content requires payment.</div>
                                    <InputError class="mt-2" :message="therapyForm.errors.allowFreeHistoricalAccess" />
                                </div>

                                <!-- How earnings are shared is chosen when the group is created; the edit form never showed it. -->
                                <div v-if="therapyForm.asCounsellor" class="mt-4 mx-auto max-w-[400px]">
                                    <div class="text-gray-600">How do you want earnings shared?</div>
                                    <div class="mt-4">
                                        <label class="flex items-center">
                                            <Checkbox name="shareEqually" v-model:checked="therapyForm.shareEqually" />
                                            <span class="ms-2 text-sm text-gray-600">Share the earnings equally.</span>
                                        </label>

                                        <InputError class="mt-2" :message="therapyForm.errors.shareEqually" />
                                    </div>
                                </div>
                                <div v-if="!therapyForm.shareEqually" class="mt-4 mx-auto max-w-[400px]">
                                    <div class="text-gray-600">What percentage will you give to the participating counsellors?</div>
                                    <InputLabel :for="fieldId('sharePercentage')" value="Percentage" />

                                    <TextInput
                                        :id="fieldId('sharePercentage')"
                                        type="number"
                                        class="mt-1 block w-full"
                                        v-model="therapyForm.sharePercentage"
                                        max="100"
                                        :min="therapyForm.asCounsellor ? 40 : 70"
                                    />

                                    <div
                                        class="mt-2 text-xs text-gray-500"
                                        v-if="therapyForm.asCounsellor"
                                    >Share percentage cannot be more than 100 and less than 40%.</div>
                                    <div
                                        class="mt-2 text-xs text-gray-500"
                                        v-else
                                    >The percentage to counsellors cannot be less than 70%.</div>
                                    <InputError class="mt-2" :message="therapyForm.errors.sharePercentage" />
                                </div>
                            </template>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <template #footer>
            <SecondaryButton @click="closeModal">cancel</SecondaryButton>
            <PrimaryButton type="submit" :form="formId" :busy="therapyForm.processing">
                {{ editing ? 'update' : 'create' }}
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
