<script setup>
// SCRUM-517: the one session form, for creating (mode "create": an Inertia post to sessions.create /
// group.sessions.create, the new session read from the page props) and editing (mode "edit": axios to
// api.sessions.update, with the session's topics too). Either way the saved session is emitted as `saved`.
// Replaces CreateSessionFormModal + UpdateSessionFormModal.
import { computed, ref, useId, watch } from 'vue';
import useScheduleTimes from '@/Composables/useScheduleTimes'
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import InPersonPlacePicker from '@/Components/InPersonPlacePicker.vue';
import TextBox from '@/Components/TextBox.vue';
import FormLoader from '@/Components/FormLoader.vue';
import Modal from '@/Components/Modal.vue';
import useAlert from "@/Composables/useAlert";
import Alert from "./Alert.vue";
import PrimaryButton from "./PrimaryButton.vue";
import SecondaryButton from "./SecondaryButton.vue";
import TopicSection from "./TopicSection.vue";
import Select from "./Select.vue";
import PreferenceItem from './PreferenceItem.vue';
import { sendForm, VALIDATION_ALERT } from '@/Support/formSubmit';
import { useForm } from '@inertiajs/vue3';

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
    therapy: {
        default: null,
    },
    // create -- SCRUM-426: a group therapy's sessions go to its own route.
    therapyType: { type: String, default: 'individual' },
    // edit: the session being edited, and the therapy's topics already loaded (for the topic picker).
    session: {
        default: null,
    },
    loadedTopics: {
        default: []
    },
    loadedTopicsPage: {
        default: 0
    },
})

const emits = defineEmits(['close', 'saved'])

const editing = props.mode === 'edit'
const { alertData, clearAlertData, setAlertData, setFailedAlertData } = useAlert()

// Every field's id (labels point at them); unique per instance, as each session badge mounts its own edit form.
const uid = useId()
const fieldId = (name) => `${uid}-${name}`
const formId = fieldId('form')

// SCRUM-379: shared start/end handling. A new session gets default times each time the form opens; an edit starts
// from the session's own (setTimes).
const { startTime, endTime, setTimes, clearTimes, timesError, computedStartTime, computedEndTime, computedNow, computedDuration } = useScheduleTimes(
    editing ? { isOpen: () => props.show } : { defaultsWhen: () => props.show }
)
const selectedCases = ref([])
const selectedTopics = ref([])
const sessionForm = useForm({
    'name': '',
    'about': '',
    'startTime': '',
    'endTime': '',
    'lng': '',
    'lat': '',
    'landmark': '',
    'type': '',
    'paymentType': '',
    'cases': [],
    // edit only
    'topics': [],
})
const busy = computed(() => sessionForm.processing)

watch(() => props.show, () => {
    if (props.show && editing) fillFromSession()
})
watch(() => props.therapy?.allowInPerson, () => {
    if (props.therapy?.allowInPerson)
        sessionForm.type = 'ONLINE'
})
watch(() => props.therapy?.paymentType, () => {
    if (props.therapy?.paymentType == 'FREE')
        sessionForm.type = 'FREE'
})
watch(() => props.therapy?.cases?.length, () => {
    if (props.therapy?.cases?.length)
        sessionForm.cases = props.therapy.cases.map((c) => c.id)
})

function fillFromSession() {
    const session = props.session

    sessionForm.name = session.name
    sessionForm.about = session.about
    sessionForm.paymentType = session.paymentType
    sessionForm.startTime = session.startTime
    setTimes(session.startTime, session.endTime)
    sessionForm.endTime = session.endTime
    sessionForm.type = session.type
    sessionForm.lng = session.lng
    sessionForm.lat = session.lat
    sessionForm.landmark = session.landmark
    sessionForm.cases = session.cases?.map((c) => c.id)
    selectedCases.value = session.cases
    sessionForm.topics = session.topics?.map((c) => c.id)
    selectedTopics.value = session.topics
}

function submit() {
    if (!sessionForm.name) {
        setFailedAlertData({
            message: "Name is required for a session.",
        });
        return
    }

    const timeError = timesError()
    if (timeError) {
        setFailedAlertData({ message: timeError })
        return
    }

    sessionForm.startTime = new Date(startTime.value).toISOString()
    sessionForm.endTime = new Date(endTime.value).toISOString()

    if (editing) updateSession()
    else createSession()
}

function createSession() {
    if (selectedCases.value.length)
        sessionForm.cases = [...selectedCases.value.map((c) => c.id)]

    if (props.therapy.paymentType == 'FREE' && !sessionForm.paymentType)
        sessionForm.paymentType = 'FREE'

    if (!props.therapy.allowInPerson && !sessionForm.type)
        sessionForm.type = 'ONLINE'

    const url = props.therapyType === 'group'
        ? route('group.sessions.create', { groupTherapyId: props.therapy.id })
        : route('sessions.create', { therapyId: props.therapy.id })

    sessionForm.transform(({ topics, ...data }) => data).post(url, {
        onStart: () => sessionForm.clearErrors(),
        onError: (err) => {
            if (err.alert) {
                setFailedAlertData({
                    message: err.alert,
                })
                return
            }

            const errKeys = Object.keys(err).join(', ')
            setFailedAlertData({
                message: `You have errors regarding the following: '${errKeys}'. Please check the form again.`,
            })
        },
        onSuccess: (page) => {
            setAlertData({
                message: 'Your session has been successfully created.',
                type: 'success',
                show: true,
            })
            if (page.props.session)
                emits('saved', page.props.session)
            closeModal()
        }
    })
}

async function updateSession() {
    sessionForm.topics = [...(selectedTopics.value ?? []).map((c) => c.id)]
    sessionForm.cases = [...(selectedCases.value ?? []).map((c) => c.id)]

    const result = await sendForm(sessionForm, () => axios.patch(
        route(`api.sessions.update`, { sessionId: props.session.id }),
        sessionForm.data(),
    ))

    if (result.ok) {
        setAlertData({
            message: 'Your session has been successfully updated.',
            type: 'success',
            show: true,
        })
        emits('saved', result.response.data.session)
        closeModal()
        return
    }

    setFailedAlertData({
        message: result.invalid ? VALIDATION_ALERT : (result.message ?? 'Something unfortunate happened. Please try again later.'),
    })
}

function clearData() {
    sessionForm.name = ''
    sessionForm.about = ''
    sessionForm.paymentType = ''
    sessionForm.lng = ''
    sessionForm.lat = ''
    sessionForm.landmark = ''
    sessionForm.startTime = ''
    sessionForm.endTime = ''
    clearTimes()
    sessionForm.type = ''
    sessionForm.cases = []
    sessionForm.topics = []
    selectedCases.value = []
    selectedTopics.value = []
    sessionForm.clearErrors()
}

function closeModal() {
    clearData()
    emits('close')
}

function addCaseToSelected(newCase) {
    selectedCases.value = [...(selectedCases.value ?? []).filter((c) => c.id !== newCase.id), newCase]
}

function removeCaseFromSelected(oldCase) {
    selectedCases.value = [...(selectedCases.value ?? []).filter((c) => c.id !== oldCase.id)]
}
</script>

<template>
    <Modal
        :show="show"
        :title="editing ? 'Update Session' : 'Create Session'"
        @close="closeModal"
        v-bind="$attrs"
    >
        <div class="relative">
            <FormLoader class="mx-auto" :show="busy" :text="editing ? 'updating session' : 'creating session'"/>
            <div class="p-4 relative">
                <form :id="formId" @submit.prevent="submit">
                    <div class="sm:px-4 pb-4">
                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('name')" value="Name" />

                                <TextInput
                                    :id="fieldId('name')"
                                    type="text"
                                    class="mt-1 block w-full"
                                    v-model="sessionForm.name"
                                    required
                                    autofocus
                                />

                                <InputError class="mt-2" :message="sessionForm.errors.name" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('about')" value="About" />

                                <TextBox
                                    :id="fieldId('about')"
                                    class="mt-1 block w-full"
                                    v-model="sessionForm.about"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">This gives the user an idea about what this session will be.</div>
                                <InputError class="mt-2" :message="sessionForm.errors.about" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapy?.allowInPerson">
                                <InputLabel :for="fieldId('type')" value="Type" />

                                <Select
                                    :id="fieldId('type')"
                                    class="mt-1 block w-full"
                                    v-model="sessionForm.type"
                                    :options="['ONLINE', {value: 'IN_PERSON', name: 'in person'}]"
                                    :default-option="'select type'"
                                    required
                                />

                                <InputError class="mt-2" :message="sessionForm.errors.type" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapy?.paymentType == 'PAID'">
                                <InputLabel :for="fieldId('paymentType')" value="Payment Type" />

                                <Select
                                    :id="fieldId('paymentType')"
                                    class="mt-1 block w-full"
                                    v-model="sessionForm.paymentType"
                                    :options="['free', 'paid']"
                                    :default-option="'select payment type'"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">If paid is selected, payment will be made before session is activated.</div>
                                <InputError class="mt-2" :message="sessionForm.errors.paymentType" />
                            </div>
                        </div>

                        <div class="p-4 rounded bg-gray-200 shadow-sm my-4" v-if="therapy?.cases?.length">
                            <div class="text-sm text-center mb-2 font-bold">Select case(s) pertaining to session</div>
                            <div class="p-2 flex justify-start items-start flex-col overflow-hidden my-2 mb-4">
                                <div class="w-full p-2 flex justify-start items-center overflow-hidden overflow-x-auto">
                                    <PreferenceItem
                                        v-for="c in therapy.cases"
                                        :key="c.id"
                                        :item="c"
                                        @select-item="(data) => addCaseToSelected(data)"
                                    />
                                </div>
                            </div>

                            <div class="text-sm text-center mb-2 font-bold">Selected cases</div>
                            <div class="p-2 flex justify-start items-center overflow-hidden overflow-x-auto my-2">
                                <template v-if="selectedCases?.length">
                                    <div
                                        v-for="c in selectedCases"
                                        :key="c.id"
                                        class="capitalize mr-3 rounded relative text-sm p-2 w-fit min-w-[100px] text-gray-700 bg-gray-300 text-center"
                                    >
                                        {{ c.name }}
                                        <button
                                            type="button"
                                            @click="() => removeCaseFromSelected(c)"
                                            :title="`remove ${c.name}`"
                                            :aria-label="`remove ${c.name}`"
                                            class="absolute -top-2 -right-2 text-sm flex justify-center items-center transition duration-75 text-center rounded-full
                                                border-2 border-gray-800 bg-gray-300 text-gray-800 w-6 h-6 hover:bg-gray-600 hover:text-white"
                                        >x</button>
                                    </div>
                                </template>
                                <div v-else class="w-full text-center text-sm text-gray-600">no selected cases</div>
                            </div>
                            <InputError class="mt-2" :message="sessionForm.errors.cases" />
                        </div>

                        <div v-if="editing" class="p-4 rounded bg-gray-200 shadow-sm my-4">
                            <TopicSection
                                :loaded-topics="loadedTopics"
                                :loaded-topics-page="loadedTopicsPage"
                                :selected-topics="session?.topics"
                                :therapy="therapy"
                                @on-data="(data) => {
                                    if (data) selectedTopics = [...data]
                                }"
                            />

                            <InputError class="mt-2" :message="sessionForm.errors.topics" />
                        </div>

                        <div class="my-4 p-4 bg-gray-200 rounded shadow-sm" v-if="therapy?.allowInPerson && sessionForm.type == 'IN_PERSON'">
                            <div class="font-bold text-start text-gray-600 capitalize my-2">location information</div>
                            <InPersonPlacePicker
                                class="mt-2 mb-4 p-2"
                                :map-id="editing ? 'sessionUpdatingMap' : 'sessionCreationMap'"
                                v-model:lat="sessionForm.lat"
                                v-model:lng="sessionForm.lng"
                                v-model:landmark="sessionForm.landmark"
                                :errors="sessionForm.errors"
                                :anonymous="!!therapy?.anonymous"
                                :initial-place="editing && session?.type === 'IN_PERSON' ? { lat: session.lat, lng: session.lng } : null"
                            />
                        </div>

                        <div class="p-4 rounded bg-gray-200 shadow-sm my-4">
                            <div class="text-sm text-center mb-2 font-bold">Start and End Times</div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('startTime')" value="Start Time" />

                                <TextInput
                                    :id="fieldId('startTime')"
                                    type="datetime-local"
                                    class="mt-1 block w-full"
                                    v-model="startTime"
                                    :min="computedNow"
                                    required
                                />

                                <div class="text-xs p-1 text-end text-gray-600">{{ computedStartTime }}</div>
                                <InputError class="mt-2" :message="sessionForm.errors.startTime" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('endTime')" value="End Time" />

                                <TextInput
                                    :id="fieldId('endTime')"
                                    type="datetime-local"
                                    class="mt-1 block w-full"
                                    v-model="endTime"
                                    :min="computedNow"
                                    required
                                />

                                <div class="text-xs p-1 text-end text-gray-600">{{ computedEndTime }}</div>
                                <InputError class="mt-2" :message="sessionForm.errors.endTime" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="computedDuration">
                                <div class="text-xs p-1 text-end text-gray-600">Duration: {{ computedDuration }} minutes</div>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <template #footer>
            <SecondaryButton @click="closeModal">cancel</SecondaryButton>
            <PrimaryButton type="submit" :form="formId" :busy="busy">
                {{ editing ? 'update' : 'create' }}
            </PrimaryButton>
        </template>
    </Modal>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
