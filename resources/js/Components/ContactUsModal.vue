<script setup>
import { computed, onBeforeMount, ref, unref, watch, watchEffect } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextBox from '@/Components/TextBox.vue';
import TextInput from '@/Components/TextInput.vue';
import FormLoader from '@/Components/FormLoader.vue';
import Modal from '@/Components/Modal.vue';
import useAlert from "@/Composables/useAlert";
import Alert from "./Alert.vue";
import PrimaryButton from "./PrimaryButton.vue";
import Select from "./Select.vue";
import { usePage } from '@inertiajs/vue3';
import useAuth from '@/Composables/useAuth';
import useErrorHandler from '@/Composables/useErrorHandler';
import { t } from '@/Support/i18n';

const { goToLogin } = useAuth()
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
const getting = ref({
    show: false,
    type: '',
})
const contactData = ref({
    'content': '',
    'type': 'GENERAL',
    'name': '',
    'organisation': '',
    'email': '',
    'addedbyType': 'User',
    'addedbyId': user ? user.id : '',
})
const contactErrors = ref({
    'content': '',
    'type': '',
    'name': '',
    'organisation': '',
    'email': '',
    'addedbyType': '',
    'addedbyId': '',
})

const computedIsCounsellor = computed(() => {
    return !!user?.counsellor
})
const computedType = computed(() => {
    return {
        SUGGESTION: t('layout.contact.type_hints.suggestion'),
        GENERAL: t('layout.contact.type_hints.general'),
        SPONSORSHIP: t('layout.contact.type_hints.sponsorship'),
        HELP: t('layout.contact.type_hints.help'),
    }[contactData.value.type]
})

async function createContact() {
    if (!contactData.value.content) {
        setFailedAlertData({
            message: t('layout.contact.content_required'),
        });
        return
    }

    if (!contactData.value.type) {
        setFailedAlertData({
            message: t('layout.contact.type_required'),
        });
        return
    }
    
    if (
        (!contactData.value.addedbyType || !contactData.value.addedbyId) && user
    ) {
        contactData.value.addedbyId = user.id
        contactData.value.addedbyType = 'User'
    }

    if (!user && !contactData.value.name) {
        setFailedAlertData({
            message: t('layout.contact.name_required'),
        });
        return
    }

    if (!user && !contactData.value.email) {
        setFailedAlertData({
            message: t('layout.contact.email_required'),
        });
        return
    }

    clearErrorData(contactErrors, [
        'content', 'name', 'email', 'organisation'
    ])

    loading.value = true
    await axios.post(route(`api.contacts.create`), {...unref(contactData)})
        .then((res) => {
            setSuccessAlertData({
                message: t('layout.contact.sent'),
            })

            if (res.data.contact)
                emits('onSuccess', res.data.contact)

            closeModal()
        })
        .catch((err) => {
            if (err.response?.status == 422 && err.response?.data?.errors) {
                setErrorData(contactErrors, err.response.data.errors, ['name', 'organisation', 'email', 'type'])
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
    contactData.value.addedbyId = user ? user.id : ''
    contactData.value.addedbyType = 'User'
    contactData.value.organisation = ''
}

function setGetting(type) {
    getting.value.type = type
    getting.value.show = true
}

function clearGetting() {
    getting.value.type = ''
    getting.value.show = false
}

function closeModal() {
    clearData()
    emits('closeModal')
}
</script>

<template>
    <Modal
        :show="show"
        labelledby="contact-us-title"
        @close="closeModal"
    >
        <div class="select-none relative">

            <div class="p-4 w-full mt-2 mb-4">
                <h2
                    id="contact-us-title"
                    class="capitalize w-fit mx-auto text-2xl font-bold bg-gradient-to-r from-gray-800 to-gray-500 bg-clip-text text-transparent mb-2"
                >{{ t('layout.contact.title') }}</h2>
                <hr>
            </div>

            <FormLoader class="mx-auto" :show="loading" :text="t('layout.contact.sending')"/>
            <div class="p-4 relative">
                <form 
                    @submit.prevent="createContact"
                >
                    <div class="overflow-hidden overflow-y-auto h-[65vh] px-4 pb-4">
                        <div class="mb-4 text-sm text-gray-600" v-if="user">
                            <div class="p-4 rounded bg-gray-200 shadow-sm">
                                {{ t('layout.contact.contacting_as', { type: contactData.addedbyType }) }}
                            </div>
                            <div v-if="computedIsCounsellor" class="p-4 rounded bg-gray-200 shadow-sm mt-4">
                                <div class="text-left text-sm font-bold mb-2">{{ t('layout.contact.may_contact_as') }}</div>
                                <div
                                    class="bg-white rounded p-2 mx-auto w-[80%] cursor-pointer my-2"
                                    v-if="contactData.addedbyType !== 'User'"
                                    @dblclick="() => {
                                        contactData.addedbyType = 'User'
                                        contactData.addedbyId = user.id
                                    }"
                                >
                                    {{ t('layout.contact.as_user') }}
                                </div>
                                <div
                                    class="bg-white rounded p-2 mx-auto w-[80%] cursor-pointer my-2"
                                    v-if="contactData.addedbyType !== 'Counsellor'"
                                    @dblclick="() => {
                                        contactData.addedbyType = 'Counsellor'
                                        contactData.addedbyId = user.counsellor?.id
                                    }"
                                >
                                    {{ t('layout.contact.as_counsellor') }}
                                </div>
                            </div>

                            <InputError class="mt-2" :message="contactErrors.addedbyId ?? contactErrors.addedbyType" />
                        </div>
                        
                        <div class="p-4 mb-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-left text-sm font-bold mb-2">{{ t('layout.contact.about_heading') }}</div>
                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="type" :value="t('layout.contact.type')" />

                                <Select
                                    id="type"
                                    class="mt-1 block w-full"
                                    v-model="contactData.type"
                                    autocomplete="type"
                                    :options="['GENERAL', 'SPONSORSHIP', 'HELP', 'SUGGESTION']"
                                    :default-option="t('layout.contact.select_type')"
                                    required
                                />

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

                        <PrimaryButton class="ms-4" :class="{ 'opacity-25': loading }" :disabled="loading">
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