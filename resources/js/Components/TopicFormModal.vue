<script setup>
// SCRUM-517: the one therapy topic form, for creating (mode "create": api.topics.create for `therapy`) and editing
// (mode "edit": api.topics.update for `topic`). The saved topic is emitted as `saved`. Replaces CreateTopicFormModal +
// UpdateTopicFormModal.
import { ref, useId, watch } from 'vue';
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
import PreferencePicker from "./PreferencePicker.vue";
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
    // edit: the topic being edited.
    topic: {
        default: null,
    },
})

const emits = defineEmits(['close', 'saved'])

const editing = props.mode === 'edit'
const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

// Every field's id (labels point at them); unique per instance, as each topic badge mounts its own edit form.
const uid = useId()
const fieldId = (name) => `${uid}-${name}`
const formId = fieldId('form')

const selectedSessions = ref([])
const topicForm = useForm({
    'name': '',
    'description': '',
    'sessions': [],
})

watch(() => props.show, () => {
    if (props.show && editing) fillFromTopic()
})

function fillFromTopic() {
    topicForm.name = props.topic.name
    topicForm.description = props.topic.description
    topicForm.sessions = props.topic.sessions?.map((c) => c.id) ?? []
    selectedSessions.value = [...(props.topic.sessions ?? [])]
}

async function submit() {
    // A new topic needs both (the server requires both: CreateTherapyTopicRequest); an edit only its name.
    if (!topicForm.name || (!editing && !topicForm.description)) {
        setFailedAlertData({
            message: editing ? 'Name is required for a topic.' : 'Name and description are required for a topic.',
        });
        return
    }

    topicForm.sessions = [...(selectedSessions.value ?? []).map((c) => c.id)]

    const result = await sendForm(topicForm, editing
        ? () => axios.patch(route(`api.topics.update`, { topicId: props.topic.id }), topicForm.data())
        : () => axios.post(route(`api.topics.create`, { therapyId: props.therapy.id }), topicForm.data()))

    if (result.ok) {
        setSuccessAlertData({
            message: editing ? 'Your topic has been successfully updated.' : 'Your topic has been successfully created.',
        })
        emits('saved', result.response.data.topic)
        closeModal()
        return
    }

    setFailedAlertData({
        message: result.invalid ? VALIDATION_ALERT : (result.message ?? 'Something unfortunate happened. Please try again later.'),
    })
}

function clearData() {
    topicForm.name = ''
    topicForm.description = ''
    topicForm.sessions = []
    topicForm.clearErrors()
    selectedSessions.value = []
}

function closeModal() {
    clearData()
    emits('close')
}
</script>

<template>
    <Modal
        :show="show"
        :title="editing ? 'Update Topic' : 'Create Topic'"
        @close="closeModal"
        v-bind="$attrs"
    >
        <div class="relative">
            <FormLoader class="mx-auto" :show="topicForm.processing" :text="editing ? 'updating topic' : 'creating topic'"/>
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
                                    v-model="topicForm.name"
                                    required
                                    autofocus
                                />

                                <InputError class="mt-2" :message="topicForm.errors.name" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel :for="fieldId('description')" value="Description" />

                                <TextBox
                                    :id="fieldId('description')"
                                    class="mt-1 block w-full"
                                    v-model="topicForm.description"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">This gives the user an idea about what this topic will be.</div>
                                <InputError class="mt-2" :message="topicForm.errors.description" />
                            </div>
                        </div>

                        <!-- SCRUM-508: the therapy's sessions this topic is about. -->
                        <section class="p-4 rounded bg-gray-200 shadow-sm my-4" :aria-labelledby="fieldId('sessions')">
                            <h3 :id="fieldId('sessions')" class="text-base font-semibold text-gray-800">Sessions</h3>
                            <p class="mt-1 mb-3 text-sm text-gray-600">Choose the therapy's sessions this topic is about.</p>
                            <PreferencePicker
                                v-if="show"
                                v-model="selectedSessions"
                                kind="sessions"
                                :lookup-params="{ therapyId: therapy?.id }"
                            />
                            <InputError class="mt-2" :message="topicForm.errors.sessions" />
                        </section>
                    </div>
                </form>
            </div>
        </div>

        <template #footer>
            <SecondaryButton @click="closeModal">cancel</SecondaryButton>
            <PrimaryButton type="submit" :form="formId" :busy="topicForm.processing">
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
