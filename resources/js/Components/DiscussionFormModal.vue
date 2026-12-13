<script setup>
// SCRUM-517: the one discussion form, for creating (mode "create": api.discussions.create, for `therapy`) and editing
// (mode "edit": api.discussions.update, for `discussion`, where its current session can be removed or swapped). The
// saved discussion is emitted as `saved`. Replaces CreateDiscussionFormModal + UpdateDiscussionFormModal.
import { computed, ref, useId, watch, watchEffect } from 'vue';
import useScheduleTimes from '@/Composables/useScheduleTimes'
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
import SessionBadge from './SessionBadge.vue';
import useAuth from '@/Composables/useAuth';
import { sendForm, VALIDATION_ALERT } from '@/Support/formSubmit';
import { useForm, usePage } from '@inertiajs/vue3';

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
    // create: what the discussion is for (a therapy or group therapy), and its sessions already loaded.
    therapy: {
        default: null,
    },
    forType: {
        default: null,
    },
    loadedSessions: {
        default: [],
    },
    // edit: the discussion being edited.
    discussion: {
        default: null,
    },
})

const emits = defineEmits(['close', 'saved'])

const editing = props.mode === 'edit'
const { alertData, clearAlertData, setSuccessAlertData, setFailedAlertData } = useAlert()
const { goToLogin } = useAuth()

// Every field's id (labels point at them); unique per instance, as each discussion badge mounts its own edit form.
const uid = useId()
const fieldId = (name) => `${uid}-${name}`
const formId = fieldId('form')

// What the discussion's sessions are searched in.
const target = computed(() => editing
    ? { id: props.discussion?.forId, type: props.discussion?.forType }
    : { id: props.therapy?.id, type: props.forType })

const sessionSearch = ref('')
const sessions = ref({data: [], page: 1})
// edit: the discussion's current session, once removed (or swapped for another).
const deletedSession = ref(null)
// SCRUM-379: shared start/end handling. A new discussion gets default times each time the form opens; an edit starts
// from the discussion's own (setTimes).
const { startTime, endTime, setTimes, clearTimes, timesError, computedStartTime, computedEndTime, computedNow, computedDuration } = useScheduleTimes(
    editing ? { isOpen: () => props.show } : { defaultsWhen: () => props.show }
)
const discussionForm = useForm({
    'name': '',
    'description': '',
    'startTime': '',
    'endTime': '',
    'sessionId': '',
    // edit only
    'deletedSessionId': '',
})

watch(() => props.show, () => {
    if (props.show && editing) fillFromDiscussion()
})
watch(() => sessionSearch.value?.length, () => {
    if (sessionSearch.value?.length)
        debouncedGetSessions()
})
watchEffect(() => {
    if (props.loadedSessions?.length)
        sessions.value.data = [...props.loadedSessions]
})

const debouncedGetSessions = _.debounce(() => {
    sessions.value.page = 1
    discussionForm.sessionId = ''
    getSessions()
}, 500)

function fillFromDiscussion() {
    discussionForm.name = props.discussion.name
    discussionForm.description = props.discussion.description
    discussionForm.startTime = props.discussion.startTime
    setTimes(props.discussion.startTime, props.discussion.endTime)
    discussionForm.endTime = props.discussion.endTime
    discussionForm.sessionId = ''
    discussionForm.deletedSessionId = null
    deletedSession.value = null
}

function toggleCurrentSession() {
    if (deletedSession.value) {
        deletedSession.value = null
        discussionForm.sessionId = props.discussion.session.id
        return
    }

    deletedSession.value = props.discussion.session
    discussionForm.sessionId = ''
}

function pickSession(session) {
    if (editing && !deletedSession.value)
        deletedSession.value = props.discussion.session

    discussionForm.sessionId = session.id
}

async function submit() {
    if (!discussionForm.name) {
        setFailedAlertData({
            message: "Name is required for a discussion.",
        });
        return
    }

    const timeError = timesError()
    if (timeError) {
        setFailedAlertData({ message: timeError })
        return
    }

    discussionForm.startTime = new Date(startTime.value).toISOString()
    discussionForm.endTime = new Date(endTime.value).toISOString()

    const { deletedSessionId, ...data } = discussionForm.data()
    const request = editing
        ? () => axios.post(route(`api.discussions.update`, { discussionId: props.discussion.id }), {
            ...data,
            deletedSessionId: deletedSession.value?.id,
        })
        : () => axios.post(route(`api.discussions.create`), {
            forId: props.therapy.id,
            forType: props.forType,
            addedbyId: usePage().props.auth.user?.counsellor?.id,
            addedbyType: 'Counsellor',
            ...data,
        })

    const result = await sendForm(discussionForm, request)

    if (result.ok) {
        setSuccessAlertData({
            message: editing ? 'The discussion has been successfully updated.' : 'The discussion has been successfully created.',
        })

        emits('saved', result.response.data.discussion)
        closeModal()
        return
    }

    // A 422 is either field errors or a refusal with only a message (e.g. a clash with another session -- SCRUM-372 QA).
    setFailedAlertData({
        message: result.invalid ? VALIDATION_ALERT : (result.message ?? 'Something unfortunate happened. Please try again later.'),
    })
}

async function getSessions() {
    if (!sessions.value.page) return

    await axios.get(route(`api.sessions.get`, {
        page: sessions.value.page,
        name: sessionSearch.value,
        therapyId: target.value.id,
        groupTherapyId: target.value.type == 'GroupTherapy' ? target.value.id : null,
    }))
    .then((res) => {
        if (sessions.value.page == 1)
            sessions.value.data = []

        sessions.value.data = [
            ...sessions.value.data,
            ...res.data.data,
        ]

        if (res.data.links.next) sessions.value.page = sessions.value.page + 1
        else sessions.value.page = 0
    })
    .catch((err) => {
        console.error(err)
        goToLogin(err)

        setFailedAlertData({
            message: err.response?.data?.message ?? 'Something unfortunate happened. Please try again later.',
        })
    })
}

function clearData() {
    discussionForm.name = ''
    discussionForm.description = ''
    discussionForm.startTime = ''
    discussionForm.endTime = ''
    clearTimes()
    discussionForm.sessionId = ''
    discussionForm.deletedSessionId = ''
    discussionForm.clearErrors()
    deletedSession.value = null
}

function closeModal() {
    clearData()
    emits('close')
}
</script>

<template>
    <Modal
        :show="show"
        :title="editing ? 'Update Discussion' : 'Create Discussion'"
        @close="closeModal"
    >
        <div class="relative">
            <FormLoader class="mx-auto" :show="discussionForm.processing" :text="editing ? 'updating discussion' : 'creating discussion'"/>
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
                                    v-model="discussionForm.name"
                                    required
                                    autofocus
                                />

                                <InputError class="mt-2" :message="discussionForm.errors.name" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('description')" value="Description" />

                                <TextBox
                                    :id="fieldId('description')"
                                    class="mt-1 block w-full"
                                    v-model="discussionForm.description"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">This gives the counsellor an idea about what is to be discussed.</div>
                                <InputError class="mt-2" :message="discussionForm.errors.description" />
                            </div>
                        </div>

                        <div class="p-4 rounded bg-gray-200 shadow-sm my-4">
                            <div v-if="editing" class="mt-4 mx-auto max-w-[400px]">
                                <div class="text-sm text-center mb-2 font-bold">Current Session</div>
                                <div v-if="discussion?.session" class="text-sm text-start mb-2 text-gray-600">Click on the session to remove or restore.</div>

                                <div
                                    v-if="discussion?.session"
                                    :class="[deletedSession ? 'bg-red-300' : 'bg-green-300']"
                                    class="flex space-x-3 justify-start items-center overflow-hidden overflow-x-auto p-2">
                                    <SessionBadge
                                        :session="discussion.session"
                                        :is-active="false"
                                        :has-actions="false"
                                        :show-details="false"
                                        @click="toggleCurrentSession"
                                        class="shrink-0 w-[60%]"
                                    />
                                </div>
                                <div v-else class="h-10 flex justify-center items-center w-full">no discussion session for now.</div>
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('sessionSearch')" class="text-center mb-2 !font-bold" value="Session" />
                                <div class="text-sm text-start mb-2 text-gray-600">Search and click sessions for this {{ target.type }} if you want to limit discussion to a specific session.</div>

                                <TextInput
                                    :id="fieldId('sessionSearch')"
                                    placeholder="search for sessions"
                                    type="text"
                                    class="mt-1 mb-2 block w-full"
                                    v-model="sessionSearch"
                                />

                                <div class="flex space-x-3 justify-start items-center overflow-hidden overflow-x-auto p-2">
                                    <template v-if="sessions.data?.length">
                                        <SessionBadge
                                            v-for="session in sessions.data"
                                            :session="session"
                                            :is-active="session.id == discussionForm.sessionId"
                                            :key="session.id"
                                            :therapy="editing ? null : therapy"
                                            :has-actions="false"
                                            @click="() => pickSession(session)"
                                            class="shrink-0 w-[60%]"
                                        />

                                        <button
                                            type="button"
                                            title="get more sessions"
                                            @click="getSessions"
                                            v-if="sessions.page && sessionSearch"
                                            class="p-2 text-gray-600 font-bold">...</button>
                                    </template>
                                    <div v-else class="h-10 flex justify-center items-center w-full">no sessions for now.</div>
                                </div>

                                <InputError class="mt-2" :message="discussionForm.errors.sessionId" />
                            </div>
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
                                <InputError class="mt-2" :message="discussionForm.errors.startTime" />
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
                                <InputError class="mt-2" :message="discussionForm.errors.endTime" />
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
            <PrimaryButton type="submit" :form="formId" :busy="discussionForm.processing">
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
