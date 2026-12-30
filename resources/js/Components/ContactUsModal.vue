<script setup>
import { computed, ref, unref } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextBox from '@/Components/TextBox.vue';
import TextInput from '@/Components/TextInput.vue';
import FormLoader from '@/Components/FormLoader.vue';
import Modal from '@/Components/Modal.vue';
import useAlert from "@/Composables/useAlert";
import Alert from "./Alert.vue";
import PrimaryButton from "./PrimaryButton.vue";
import { usePage } from '@inertiajs/vue3';
import useErrorHandler from '@/Composables/useErrorHandler';
import { t } from '@/Support/i18n';

// SCRUM-580 (SCRUM-560 M2): posts to the web route (support.messages.store). The server decides who it is from: a
// signed-in person's own account, or a guest's name and email. `website` is a honeypot, hidden from people. SCRUM-583
// replaces this form with the shared one on the /support page.
const FIELDS = ['content', 'type', 'name', 'organisation', 'email']

const { clearErrorData, setErrorData } = useErrorHandler()
const { alertData, clearAlertData, setSuccessAlertData, setFailedAlertData } = useAlert()

const user = usePage().props.auth.user

const props = defineProps({
    show: {
        default: false,
        type: Boolean
    },
})

const emits = defineEmits(['closeModal', 'onSuccess'])

const loading = ref(false)
const contactData = ref({
    'content': '',
    'type': 'GENERAL',
    'name': '',
    'organisation': '',
    'email': '',
    'website': '',
})
const contactErrors = ref(Object.fromEntries(FIELDS.map((field) => [field, ''])))

const typeOptions = computed(() => [
    { value: 'GENERAL', name: t('layout.contact.types.GENERAL') },
    { value: 'SPONSORSHIP', name: t('layout.contact.types.SPONSORSHIP') },
    { value: 'HELP', name: t('layout.contact.types.HELP') },
    { value: 'SUGGESTION', name: t('layout.contact.types.SUGGESTION') },
])

const computedType = computed(() => {
    return {
        SUGGESTION: t('layout.contact.type_hints.suggestion'),
        GENERAL: t('layout.contact.type_hints.general'),
        SPONSORSHIP: t('layout.contact.type_hints.sponsorship'),
        HELP: t('layout.contact.type_hints.help'),
    }[contactData.value.type]
})

async function createContact() {
    clearErrorData(contactErrors, FIELDS)

    loading.value = true
    await axios.post(route('support.messages.store'), { ...unref(contactData) })
        .then((res) => {
            const reference = res.data?.contact?.reference
            setSuccessAlertData({
                message: reference ? t('layout.contact.sent_reference', { reference }) : t('layout.contact.sent'),
            })

            if (res.data.contact)
                emits('onSuccess', res.data.contact)

            closeModal()
        })
        .catch((err) => {
            if (err.response?.status == 422 && err.response?.data?.errors) {
                setErrorData(contactErrors, err.response.data.errors, FIELDS)
                return
            }

            // The page's session ended (CSRF token expired): the form stays open with their words in it.
            if (err.response?.status == 419) {
                setFailedAlertData({ message: t('layout.contact.expired') })
                return
            }

            if (err.response?.status == 429) {
                setFailedAlertData({ message: t('layout.contact.too_many') })
                return
            }

            if (err.response?.data?.message) {
                setFailedAlertData({
                    message: err.response.data.message,
                })
                return
            }

            setFailedAlertData({
                message: t('common.errors.try_later'),
            })
        })

    loading.value = false
}

function clearData() {
    contactData.value.content = ''
    contactData.value.name = ''
    contactData.value.email = ''
    // Back to the form's starting type, so a reopened form isn't left without one.
    contactData.value.type = 'GENERAL'
    contactData.value.organisation = ''
    contactData.value.website = ''
    clearErrorData(contactErrors, FIELDS)
}

function closeModal() {
    clearData()
    emits('closeModal')
}
</script>

<template>
    <Modal
        :show="show"
        :title="t('layout.contact.title')"
        @close="closeModal"
    >
        <div class="select-none relative">


            <FormLoader class="mx-auto" :show="loading" :text="t('layout.contact.sending')"/>
            <div class="p-4 relative">
                <form 
                    @submit.prevent="createContact"
                >
                    <div class="px-4 pb-4">
                        <!-- SCRUM-580: a honeypot -- hidden from people and screen readers; a bot that fills it is answered as if sent. -->
                        <div class="absolute -left-[10000px] top-auto w-px h-px overflow-hidden" aria-hidden="true">
                            <input id="contact-website" v-model="contactData.website" type="text" name="website" tabindex="-1" autocomplete="off" />
                        </div>

                        <div class="p-4 mb-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-left text-sm font-bold mb-2">{{ t('layout.contact.about_heading') }}</div>
                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="type" :value="t('layout.contact.type')" />

                                <!-- SCRUM-580: a plain select, so the types' names keep their own capitals. -->
                                <select
                                    id="type"
                                    v-model="contactData.type"
                                    class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                                    required
                                >
                                    <option v-for="option in typeOptions" :key="option.value" :value="option.value">{{ option.name }}</option>
                                </select>

                                <div class="mt-2 text-xs text-gray-500" v-if="computedType">{{ computedType }}</div>
                                <InputError class="mt-2" :message="contactErrors.type" />
                            </div>
                        </div>
                        
                        <div class="p-4 mb-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-left text-sm font-bold mb-2">{{ t('layout.contact.details') }}</div>
                            <template v-if="!user">
                                <div class="mt-4 mx-auto max-w-[400px]">
                                    <InputLabel for="name" :value="t('layout.contact.name')" />

                                    <TextInput
                                        id="name"
                                        class="mt-1 block w-full"
                                        v-model="contactData.name"
                                    />

                                    <InputError class="mt-2" :message="contactErrors.name" />
                                </div>
                                
                                <div class="mt-4 mx-auto max-w-[400px]">
                                    <InputLabel for="email" :value="t('layout.contact.email')" />

                                    <TextInput
                                        id="email"
                                        type="email"
                                        class="mt-1 block w-full"
                                        v-model="contactData.email"
                                    />

                                    <InputError class="mt-2" :message="contactErrors.email" />
                                </div>
                            </template>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="organisation" :value="t('layout.contact.organisation')" />

                                <TextInput
                                    id="organisation"
                                    class="mt-1 block w-full"
                                    v-model="contactData.organisation"
                                />

                                <InputError class="mt-2" :message="contactErrors.organisation" />
                            </div>

                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="content" :value="t('layout.contact.content')" />

                                <TextBox
                                    id="content"
                                    class="mt-1 block w-full"
                                    v-model="contactData.content"
                                    rows="5"
                                />

                                <div class="mt-2 text-xs text-gray-500">{{ t('layout.contact.content_hint') }}</div>
                                <InputError class="mt-2" :message="contactErrors.content" />
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-end mt-4">

                        <PrimaryButton class="ms-4" :busy="loading">
                            {{ t('layout.contact.send') }}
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