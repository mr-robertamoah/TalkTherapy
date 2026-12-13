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
import { useForm, usePage } from '@inertiajs/vue3';
import useEnums from '@/Composables/useEnums';
import CounsellorComponent from './CounsellorComponent.vue';
import useLoader from '@/Composables/useLoader';
import useTherapyFormValidation from '@/Composables/useTherapyFormValidation';

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()
const { PaymentTypeEnum, SessionTypeEnum } = useEnums()
const { loader, showLoader, hideLoader } = useLoader()
const { validateTherapyForm } = useTherapyFormValidation()
// SCRUM-153 (TT-7.2a): sourced from the backend's config('currencies.supported') (shared via
// Inertia), not hardcoded -- previously defaulted to the Cedi symbol 'GHȻ', a free-text value
// that would fail the backend's new supported-currency validation unless manually overwritten.
const supportedCurrencies = usePage().props.supportedCurrencies ?? []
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

const counsellors = ref({ data: [], page: 1, selected: [] });
const counsellorSearch = ref("");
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
})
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
            therapyForm.about = props.therapy.about
            therapyForm.paymentType = props.therapy.paymentType
            therapyForm.sessionType = props.therapy.sessionType
            therapyForm.maxSessions = props.therapy.maxSessions
            therapyForm.maxUsers = props.therapy.maxUsers
            therapyForm.maxCounsellors = props.therapy.maxCounsellors
            therapyForm.allowAnyone = !!props.therapy.allowAnyone
            therapyForm.public = !!props.therapy.public
            therapyForm.allowInPerson = !!props.therapy.allowInPerson
            therapyForm.anonymous = !!props.therapy.anonymous
            // SCRUM-380: booleans the resource may leave out arrive as undefined, which the Checkbox's
            // `checked` prop rejects (a Vue warning) -- coerced above.
            if (props.therapy.paymentData) {
                therapyForm.inPersonAmount = props.therapy.paymentData['inPersonAmount']
                therapyForm.amount = props.therapy.paymentData['amount']
                therapyForm.currency = props.therapy.paymentData['currency']
                therapyForm.per = props.therapy.paymentData['per']
                therapyForm.shareEqually = !!props.therapy.paymentData['shareEqually']
                therapyForm.sharePercentage = props.therapy.paymentData['sharePercentage']
            }
            therapyForm.cases = [...props.therapy.cases.map((c) => c.id)]
        }
    }
)
watch(
  () => counsellorSearch.value?.length,
  () => {
    if (counsellorSearch.value?.length) debouncedGetCounsellors();
  }
);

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

    if (counsellors.value.selected.length)
        therapyForm.counsellorIds = counsellors.value.selected.map((c) => c.id)

    therapyForm.patch(route(`group.therapies.update`, { groupTherapyId: props.therapy.id }), {
        onStart: () => {
            showLoader('updating')
        },
        onFinish: () => {
            hideLoader()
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
      console.log(res);
      if (counsellors.value.page == 1) counsellors.value.data = [];

      counsellors.value.data = [...counsellors.value.data, ...res.data.data];

      updatePage(res, counsellors);
    })
    .catch((err) => {
      console.log(err);
    })
    .finally(() => {
      hideLoader();
    });
}

function selectCounsellor(counsellor) {
    let selected = counsellors.value.selected.find((c) => c.id == counsellor.id)

    if (selected) return

    counsellors.value.selected.push(counsellor)
}

function removeCounsellor(counsellor) {
    let selectedIdx = counsellors.value.selected.findIndex((c) => c.id == counsellor.id)

    if (selectedIdx <= -1) return

    counsellors.value.selected.splice(selectedIdx, 1)
}

function updatePage(res, data) {
  if (res.data.links.next) data.value.page = data.value.page + 1;
  else data.value.page = 0;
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
    therapyForm.currency = defaultCurrency
    therapyForm.per = ''
    therapyForm.cases = []
    therapyForm.counsellorIds = []
}

function closeModal() {
    clearData()
    emits('closeModal')
}
</script>

<template>
    <Modal
        :show="show"
        title="Update Group Therapy"
        @close="closeModal"
    >
        <div class="relative">


            <FormLoader class="mx-auto" :show="loader.show && loader.type == 'updating'" :text="`updating group therapy`"/>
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
                                <InputLabel for="about" value="About" />

                                <TextBox
                                    id="about"
                                    class="mt-1 block w-full"
                                    v-model="therapyForm.about"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">This gives the potential counsellor and user a background story to start with.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.about" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="remember" v-model:checked="therapyForm.anonymous" />
                                    <span class="ms-2 text-sm text-gray-600">Stay anonymous.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, users will be anonymous by default, unless they choose not to be so when joining.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.anonymous" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="remember" v-model:checked="therapyForm.allowInPerson" />
                                    <span class="ms-2 text-sm text-gray-600">Allow in person sessions.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, counsellors can schedule in-person sessions with you.</div>
                                <InPersonNote :in-person="!!therapyForm.allowInPerson" :anonymous="!!therapyForm.anonymous" />
                                <InputError class="mt-2" :message="therapyForm.errors.allowInPerson" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <label class="flex items-center">
                                    <Checkbox name="remember" v-model:checked="therapyForm.allowAnyone" />
                                    <span class="ms-2 text-sm text-gray-600">Allow anyone to join.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">If you check this box, users can join without sending a requests.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.allowAnyone" />
                            </div>
                        </div>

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

                        <div
                            class="p-4 rounded bg-gray-200 my-4 shadow-sm min-h-[100px]"
                        >
                            <div
                                class="w-full capitalize mt-4 mb-1 text-lg font-medium text-gray-600"
                            >
                                Counsellor Search
                            </div>
                            <div
                                v-if="loader.show && loader.type == 'counsellors'"
                                class="text-center text-sm w-full my-4 text-green-600 bg-green-200"
                            >
                                getting counsellors
                            </div>
                            <div class="text-left text-sm mb-2 text-gray-600">
                                Type name or username of counsellor in order to search. Then double click counsellor
                                to select counsellor. Selected counsellors will be sent a request to join therapy.
                            </div>
                            <div class="w-full flex justify-center items-center my-4">
                                <TextInput
                                v-model="counsellorSearch"
                                class="w-[90%]"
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

                                    <div
                                        title="get more counsellors"
                                        @click="getCounsellors"
                                        v-if="counsellors.page"
                                        class="cursor-pointer p-2 text-gray-600 font-bold"
                                    >
                                        ...
                                    </div>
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
                        </div>
                        <hr class="my-4">

                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-sm text-gray-600 text-start mb-4 font-semibold">You cannot update payment after the first session.</div>
                            <div class="mx-auto max-w-[400px]">
                                <label class="flex items-center" :disabled="therapyForm.paymentType == PaymentTypeEnum.free">
                                    <Checkbox :disabled="therapyForm.paymentType == PaymentTypeEnum.free" name="remember" v-model:checked="therapyForm.public" />
                                    <span class="ms-2 text-sm text-gray-600">Share to public.</span>
                                </label>

                                <div class="mt-2 text-xs text-gray-500">Free therapies are public. Do not worry about your anonymity. If you check anonymous, you will still stay anonymous even when the therapy is shared to the public.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.public" />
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

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="maxUsers" value="Maximum Users" />

                                <TextInput
                                    id="maxUsers"
                                    type="number"
                                    class="mt-1 block w-full"
                                    v-model.number="therapyForm.maxUsers"
                                    steps="1"
                                />

                                <div class="mt-2 text-xs text-gray-500">This is the maximum number of users that can join the group therapy.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.maxUsers" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="maxCounsellors" value="Maximum Counsellors" />

                                <TextInput
                                    id="maxCounsellors"
                                    type="number"
                                    class="mt-1 block w-full"
                                    v-model.number="therapyForm.maxCounsellors"
                                    steps="1"
                                />
                                
                                <div class="mt-2 text-xs text-gray-500">This is the maximum number of counsellors that can join the group therapy.</div>
                                <InputError class="mt-2" :message="therapyForm.errors.maxCounsellors" />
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
                                    :options="[PaymentTypeEnum.free, PaymentTypeEnum.paid]"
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

                            <template>
                                <div class="mt-4 mx-auto max-w-[400px]">
                                    <div class="text-gray-600">How do you want earnings shared?</div>
                                    <div class="mt-4">
                                        <label class="flex items-center">
                                            <Checkbox name="remember" v-model:checked="therapyForm.shareEqually" />
                                            <span class="ms-2 text-sm text-gray-600">Share the earnings equally.</span>
                                        </label>

                                        <div class="mt-2 text-xs text-gray-500">If you check this box, users can join without sending a requests.</div>
                                        <InputError class="mt-2" :message="therapyForm.errors.shareEqually" />
                                    </div>
                                </div>
                                <div v-if="!therapyForm.shareEqually" class="mt-4 mx-auto max-w-[400px]">
                                    <div class="text-gray-600">What percentage will you give to the participating counsellors?</div>
                                    <div >
                                        <InputLabel for="percentage" value="Percentage" />

                                        <TextInput
                                            id="percentage"
                                            type="number"
                                            class="mt-1 block w-full"
                                            v-model="therapyForm.sharePercentage"
                                            max="100"
                                            :min="therapyForm.asCounsellor ? 40 : 70"
                                        />
                                        
                                        <div 
                                            class="mt-2 text-xs text-gray-500" 
                                            v-if="therapy.addedby.isCounsellor && therapy.addedby.userId == $page.props.auth.user?.id"
                                        >Share percentage cannot be more than 100 and less than 40%.</div>
                                        <div 
                                            class="mt-2 text-xs text-gray-500" 
                                            v-else
                                        >The percentage to counsellors cannot be less than 70%.</div>
                                        <InputError class="mt-2" :message="therapyForm.errors.sharePercentage" />
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>

                    <div class="flex items-center justify-end mt-4">

                        <PrimaryButton class="ms-4" :busy="loader.show">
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