<script setup>
// SCRUM-517: the one session form, for creating (mode "create": an Inertia post to sessions.create /
// group.sessions.create, the new session read from the page props) and editing (mode "edit": axios to
// api.sessions.update, with the session's topics too). Either way the saved session is emitted as `saved`.
// Replaces CreateSessionFormModal + UpdateSessionFormModal.
import { freeSessionIsPublic } from '@/Support/therapyForm'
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
import PreferencePicker from "./PreferencePicker.vue";
import Select from "./Select.vue";
import { sendForm } from '@/Support/formSubmit';
import { t } from '@/Support/i18n';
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
    // 'individual' | 'group', from the caller (the therapy page knows it). Create: SCRUM-426, a group therapy's
    // sessions go to its own route. Both: SCRUM-508, a group session's form has no topic picker.
    therapyType: { type: String, default: 'individual' },
    // edit: the session being edited.
    session: {
        default: null,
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
// SCRUM-508: topics belong to 1:1 therapies only (SCRUM-379: api.topics.get resolves a Therapy by id), so a group
// session's form has no topic picker. The session's own forType (when its therapy was loaded) agrees with the prop.
const freeInPublicTherapy = computed(() => freeSessionIsPublic(props.therapy) && String(sessionForm.paymentType ?? '').toUpperCase() === 'FREE')
const forGroup = computed(() => props.therapyType === 'group' || props.session?.forType === 'group')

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
    sessionForm.cases = session.cases?.map((c) => c.id) ?? []
    selectedCases.value = [...(session.cases ?? [])]
    sessionForm.topics = session.topics?.map((c) => c.id) ?? []
    selectedTopics.value = [...(session.topics ?? [])]
}

function submit() {
    if (!sessionForm.name) {
        setFailedAlertData({
            message: t('sessions.form.name_required'),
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
                message: t('sessions.form.field_errors', { fields: errKeys }),
            })
        },
        onSuccess: (page) => {
            setAlertData({
                message: t('sessions.form.created'),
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
            message: t('sessions.form.updated'),
            type: 'success',
            show: true,
        })
        emits('saved', result.response.data.session)
        closeModal()
        return
    }

    setFailedAlertData({
        message: result.invalid ? t('sessions.form.validation') : (result.message ?? t('common.errors.try_later')),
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
</script>

<template>
    <Modal
        :show="show"
        :title="editing ? t('sessions.form.edit_title') : t('sessions.form.create_title')"
        @close="closeModal"
        v-bind="$attrs"
    >
        <div class="relative">
            <FormLoader class="mx-auto" :show="busy" :text="editing ? t('sessions.form.updating') : t('sessions.form.creating')"/>
            <div class="p-4 relative">
                <form :id="formId" @submit.prevent="submit">
                    <div class="sm:px-4 pb-4">
                        <div class="p-4 rounded bg-gray-200 shadow-sm">
                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('name')" :value="t('sessions.form.name')" />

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
                                <InputLabel :for="fieldId('about')" :value="t('sessions.form.about')" />

                                <TextBox
                                    :id="fieldId('about')"
                                    class="mt-1 block w-full"
                                    v-model="sessionForm.about"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">{{ t('sessions.form.about_help') }}</div>
                                <InputError class="mt-2" :message="sessionForm.errors.about" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapy?.allowInPerson">
                                <InputLabel :for="fieldId('type')" :value="t('sessions.form.type')" />

                                <Select
                                    :id="fieldId('type')"
                                    class="mt-1 block w-full"
                                    v-model="sessionForm.type"
                                    :options="[{ value: 'ONLINE', name: t('sessions.form.online') }, { value: 'IN_PERSON', name: t('sessions.form.in_person') }]"
                                    :default-option="t('sessions.form.type_choose')"
                                    required
                                />

                                <InputError class="mt-2" :message="sessionForm.errors.type" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]" v-if="therapy?.paymentType == 'PAID'">
                                <InputLabel :for="fieldId('paymentType')" :value="t('sessions.form.payment_type')" />

                                <Select
                                    :id="fieldId('paymentType')"
                                    class="mt-1 block w-full"
                                    v-model="sessionForm.paymentType"
                                    :options="[{ value: 'free', name: t('sessions.form.free') }, { value: 'paid', name: t('sessions.form.paid') }]"
                                    :default-option="t('sessions.form.payment_choose')"
                                    required
                                />

                                <div class="mt-2 text-xs text-gray-500">{{ t('sessions.form.payment_help') }}</div>
                                <!-- SCRUM-592: a free session of a public therapy is readable by anyone signed in (SCRUM-597). -->
                                <p v-if="freeInPublicTherapy" class="mt-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" role="note">
                                    {{ t('sessions.form.free_public_warning') }}
                                </p>
                                <InputError class="mt-2" :message="sessionForm.errors.paymentType" />
                            </div>
                        </div>

                        <!-- SCRUM-508: the session's cases, from its therapy's; and (when editing) its topics. -->
                        <section v-if="therapy?.cases?.length" class="p-4 rounded bg-gray-200 shadow-sm my-4" :aria-labelledby="fieldId('cases')">
                            <h3 :id="fieldId('cases')" class="text-base font-semibold text-gray-800">{{ t('sessions.form.cases') }}</h3>
                            <p class="mt-1 mb-3 text-sm text-gray-600">{{ t('sessions.form.cases_help') }}</p>
                            <PreferencePicker v-if="show" v-model="selectedCases" kind="cases" :options="therapy.cases" />
                            <InputError class="mt-2" :message="sessionForm.errors.cases" />
                        </section>

                        <section v-if="editing && !forGroup" class="p-4 rounded bg-gray-200 shadow-sm my-4" :aria-labelledby="fieldId('topics')">
                            <h3 :id="fieldId('topics')" class="text-base font-semibold text-gray-800">{{ t('sessions.form.topics') }}</h3>
                            <p class="mt-1 mb-3 text-sm text-gray-600">{{ t('sessions.form.topics_help') }}</p>
                            <PreferencePicker
                                v-if="show"
                                v-model="selectedTopics"
                                kind="topics"
                                :lookup-params="{ therapyId: therapy?.id }"
                            />
                            <InputError class="mt-2" :message="sessionForm.errors.topics" />
                        </section>

                        <div class="my-4 p-4 bg-gray-200 rounded shadow-sm" v-if="therapy?.allowInPerson && sessionForm.type == 'IN_PERSON'">
                            <div class="font-bold text-start text-gray-600 my-2">{{ t('sessions.form.location') }}</div>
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
                            <div class="text-sm text-center mb-2 font-bold">{{ t('sessions.form.times') }}</div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('startTime')" :value="t('sessions.form.start_time')" />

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
                                <InputLabel :for="fieldId('endTime')" :value="t('sessions.form.end_time')" />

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
                                <div class="text-xs p-1 text-end text-gray-600">{{ t('sessions.form.duration', { minutes: computedDuration }) }}</div>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <template #footer>
            <SecondaryButton @click="closeModal">{{ t('sessions.form.cancel') }}</SecondaryButton>
            <PrimaryButton type="submit" :form="formId" :busy="busy">
                {{ editing ? t('sessions.form.update') : t('sessions.form.create') }}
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
