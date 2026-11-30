<script setup>
import useModal from "@/Composables/useModal"
import { ref, watch } from 'vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextBox from '@/Components/TextBox.vue';
import FormLoader from '@/Components/FormLoader.vue';
import Modal from '@/Components/Modal.vue';
import useErrorHandler from "@/Composables/useErrorHandler";
import useAlert from "@/Composables/useAlert";
import Alert from "./Alert.vue";
import { usePage } from "@inertiajs/vue3";
import PrimaryButton from "./PrimaryButton.vue";
import StyledLink from "./StyledLink.vue";
import CounsellorCreationSteps from "./CounsellorCreationSteps.vue";
import { computed } from "vue";
import { t } from "@/Support/i18n";

const { modalData, closeModal, showModal } = useModal()
const { setErrorData } = useErrorHandler()
const { alertData, clearAlertData, setAlertData } = useAlert()

const props = defineProps({
    // SCRUM-483: null shows layout.become_counsellor.button ("become").
    text: {
        type: String,
        default: null
    }
})

const emits = defineEmits(['successful'])

const step = ref(usePage().props.counsellorCreationStep)
const counsellorId = ref(usePage().props.auth.user?.counsellor?.id ?? 0)
const loading = ref(false)
const registrationData = ref({
    'name': '',
    'about': '',
})
const registrationErrors = ref({
    'name': '',
    'about': '',
})

watch(
    () => usePage().props.counsellorCreationStep,
    () => {
        step.value = usePage().props.counsellorCreationStep
    }
)
watch(
    () => usePage().props.auth.user?.counsellor?.id,
    () => {
        counsellorId.value = usePage().props.auth.user?.counsellor?.id ?? 0
    }
)
watch(
    () => registrationData.value.name,
    () => {
        if (registrationErrors.value.name?.length)
            registrationErrors.value.name = ''
    }
)
 
async function becomeCounsellor() {
    loading.value = true

    await axios
    .post(route(`counsellors.create`), {
        ...registrationData.value
    })
    .then((res) => {
        console.log(res)
        
        setAlertData({
            message: t('layout.become_counsellor.created'),
            type: 'success',
            show: true,
        })
        counsellorId.value = res.data.counsellor.id
        emits('successful', res.data.counsellor)
        step.value = 1
        clearData()
        closeModal()
    })
    .catch((err) => {
        console.log(err)
        if (err.response?.data?.message) {
            setAlertData({
                message: err.response.data.message,
                type: 'failed',
                show: true,
            })
            return
        }

        if (err.response?.status == 422 && err.response?.data?.errors) {
            setErrorData(registrationErrors, err.response.data.errors, ['name', 'about'])
            return
        }

        setAlertData({
            message: t('common.errors.try_later'),
            type: 'failed',
            show: true,
        })
    })
    .finally(() => {
        loading.value = false
    })
}

const nameError = computed(() => registrationErrors.value.name)
const buttonText = computed(() => props.text ?? t('layout.become_counsellor.button'))

function clearData() {
    registrationData.value.name = ''
    registrationData.value.about = ''
}

function clickedBecome() {
    showModal('counsellor')
}
</script>

<template>
    <div>
        <PrimaryButton v-if="step < 1" @click="clickedBecome" class="capitalize text-center text-nowrap">{{ buttonText }}</PrimaryButton>
        <StyledLink
            v-else-if="step == 1"
            :href="route('counsellor.show', counsellorId)"
            :text="t('layout.become_counsellor.verify_link')"
            class="text-center"
        />
        <div
            class="p-2 bg-green-700 text-green-200 rounded select-none cursor-none w-fit"
            v-else-if="step == 4">{{ t('layout.become_counsellor.certified') }}</div>
        <div
            class="p-2 bg-blue-700 text-blue-200 rounded select-none cursor-none w-fit"
            v-else-if="step > 1">{{ t('layout.become_counsellor.verified') }}</div>
        <Modal
            :show="modalData.show"
            @close="closeModal"
        >
            <div class="p-4">

                <div class="w-full mt-2 mb-4">
                    <div
                        class="w-fit mx-auto text-2xl font-bold bg-gradient-to-r from-gray-800 to-gray-500 bg-clip-text text-transparent mb-2"
                    >{{ t('layout.become_counsellor.title') }}</div>
                    <hr>
                </div>
                <p class="mt-1 text-sm text-gray-600" v-if="!$page.props.auth.user?.isAdult">
                    {{ t('layout.become_counsellor.adult_notice') }}
                </p>

                <CounsellorCreationSteps
                    class="mt-8"
                    :current-step="1"
                    :light="false"
                />

                <div class="relative">
                    <FormLoader class="mx-auto" :show="loading" :text="t('layout.become_counsellor.sending')"/>
                    <form 
                        @submit.prevent="becomeCounsellor"
                    >

                        <div class="mt-4 mx-auto max-w-[400px]">
                            <InputLabel for="name" :value="t('layout.become_counsellor.name')" />

                            <TextInput
                                id="name"
                                type="text"
                                class="mt-1 block w-full"
                                v-model="registrationData.name"
                                :required="$page.props.auth.user?.fullName ? false : true"
                                autofocus
                            />

                            <div class="mt-2 text-xs text-gray-500">
                                {{
                                    $page.props.auth.user?.fullName
                                        ? t('layout.become_counsellor.name_optional_hint')
                                        : t('layout.become_counsellor.name_required_hint')
                                }}
                            </div>
                            <InputError class="mt-2" :message="nameError" />
                        </div>

                        <div class="mt-4 mx-auto max-w-[400px]">
                            <InputLabel for="about" :value="t('layout.become_counsellor.about')" />

                            <TextBox
                                id="about"
                                class="mt-1 block w-full"
                                v-model="registrationData.about"
                            />

                            <div class="mt-2 text-xs text-gray-500">{{ t('layout.become_counsellor.about_hint') }}</div>
                            <InputError class="mt-2" :message="registrationErrors.about" />
                        </div>

                        <div class="flex items-center justify-end mt-4">

                            <PrimaryButton class="ms-4" :class="{ 'opacity-25': loading }" :disabled="loading">
                                {{ t('layout.become_counsellor.submit') }}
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
    </div>
</template>