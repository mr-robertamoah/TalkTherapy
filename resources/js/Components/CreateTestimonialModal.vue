<script setup>
import { computed, ref, unref } from 'vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextBox from '@/Components/TextBox.vue';
import FormLoader from '@/Components/FormLoader.vue';
import Modal from '@/Components/Modal.vue';
import useAlert from "@/Composables/useAlert";
import Alert from "./Alert.vue";
import PrimaryButton from "./PrimaryButton.vue";
import { usePage } from '@inertiajs/vue3';
import useAuth from '@/Composables/useAuth';
import useErrorHandler from '@/Composables/useErrorHandler';
import { t } from '@/Support/i18n';

const { goToLogin } = useAuth()
const { clearErrorData } = useErrorHandler()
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
const testimonialData = ref({
    'content': '',
    'addedbyType': 'User',
    'addedbyId': user ? user.id : '',
})
const testimonialErrors = ref({
    'content': '',
    'addedbyType': '',
    'addedbyId': '',
})

const computedIsCounsellor = computed(() => {
    return !!user?.counsellor
})

async function createTestimonial() {
    if (!testimonialData.value.content) {
        setFailedAlertData({
            message: t('profile.testimonials.content_required'),
        });
        return
    }
    
    if (
        !testimonialData.value.addedbyType || !testimonialData.value.addedbyId
    ) {
        testimonialData.value.addedbyId = user.id
        testimonialData.value.addedbyId = 'User'
    }

    clearErrorData(testimonialErrors, [
        'content', 
    ])

    loading.value = true

    await axios.post(route(`api.testimonials.create`), {...unref(testimonialData)})
        .then((res) => {
            console.log(res)
            
            setSuccessAlertData({
                message: t('profile.testimonials.added'),
            })

            if (res.data.testimonial)
                emits('onSuccess', res.data.testimonial)

            closeModal()
        })
        .catch((err) => {
            console.log(err)
            goToLogin(err)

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
    testimonialData.value.content = ''
    testimonialData.value.addedbyId = user ? user.id : ''
    testimonialData.value.addedbyType = 'User'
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
        @close="closeModal"
    >
        <div class="select-none relative">

            <div class="p-4 w-full mt-2 mb-4">
                <div
                    class="capitalize w-fit mx-auto text-2xl font-bold bg-gradient-to-r from-gray-800 to-gray-500 bg-clip-text text-transparent mb-2"
                >{{ t('profile.testimonials.add_title') }}</div>
                <hr>
            </div>

            <FormLoader class="mx-auto" :show="loading" :text="t('profile.testimonials.adding')"/>
            <div class="p-4 relative">
                <form 
                    @submit.prevent="createTestimonial"
                >
                    <div class="overflow-hidden overflow-y-auto h-[65vh] px-4 pb-4">
                        <div class="mb-4 text-sm text-gray-600">
                            <div class="p-4 rounded bg-gray-200 shadow-sm">
                                {{ t('profile.testimonials.adding_as', { type: testimonialData.addedbyType }) }}
                            </div>
                            <div v-if="computedIsCounsellor" class="p-4 rounded bg-gray-200 shadow-sm mt-4">
                                <div class="text-left text-sm font-bold mb-2">{{ t('profile.testimonials.add_as') }}</div>
                                <div
                                    class="bg-white rounded p-2 mx-auto w-[80%] cursor-pointer my-2"
                                    v-if="testimonialData.addedbyType !== 'User'"
                                    @dblclick="() => {
                                        testimonialData.addedbyType = 'User'
                                        testimonialData.addedbyId = user.id
                                    }"
                                >
                                    {{ t('profile.testimonials.add_as_user') }}
                                </div>
                                <div
                                    class="bg-white rounded p-2 mx-auto w-[80%] cursor-pointer my-2"
                                    v-if="testimonialData.addedbyType !== 'Counsellor'"
                                    @dblclick="() => {
                                        testimonialData.addedbyType = 'Counsellor'
                                        testimonialData.addedbyId = user.counsellor?.id
                                    }"
                                >
                                    {{ t('profile.testimonials.add_as_counsellor') }}
                                </div>
                            </div>

                            <InputError class="mt-2" :message="testimonialErrors.addedbyId ?? testimonialErrors.addedbyType" />
                        </div>
                        
                        <div class="p-4 mb-4 rounded bg-gray-200 shadow-sm">
                            <div class="text-left text-sm font-bold mb-2">{{ t('profile.testimonials.details') }}</div>
                            <div class="mt-4 mx-auto max-w-[400px]">
                                <InputLabel for="content" :value="t('profile.testimonials.content')" />

                                <TextBox
                                    id="content"
                                    class="mt-1 block w-full"
                                    v-model="testimonialData.content"
                                    rows="8"
                                />

                                <div class="mt-2 text-xs text-gray-500">{{ t('profile.testimonials.content_hint') }}</div>
                                <InputError class="mt-2" :message="testimonialErrors.content" />
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-end mt-4">

                        <PrimaryButton class="ms-4" :class="{ 'opacity-25': loading }" :disabled="loading">
                            {{ t('profile.testimonials.add_button') }}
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