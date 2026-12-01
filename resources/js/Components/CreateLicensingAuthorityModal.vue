<script setup>
import CountrySelect from '@/Components/CountrySelect.vue';
import { computed, ref, watch } from 'vue';
import FormLoader from './FormLoader.vue';
import InputError from './InputError.vue';
import InputLabel from './InputLabel.vue';
import Modal from './Modal.vue';
import PrimaryButton from './PrimaryButton.vue';
import TextBox from './TextBox.vue';
import TextInput from './TextInput.vue';
import useErrorHandler from '@/Composables/useErrorHandler';
import useAlert from '@/Composables/useAlert';
import Alert from './Alert.vue';
import Select from './Select.vue';
import { t } from '@/Support/i18n';

const { setErrorData, clearError } = useErrorHandler()
const { alertData, clearAlertData, setAlertData, setFailedAlertData } = useAlert()

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    addedbyType: {
        type: String,
        default: 'Counsellor'
    },
    addedbyId: {
        type: Number,
        default: 0
    },
})

const emits = defineEmits(['closeModal', 'afterCreating'])

// The Select sends each value upper-cased (GOVERNMENTAL, NUMBER...) and shows the name capitalised.
const typeOptions = computed(() => [
    { value: 'Governmental', name: t('counsellors.edit.licensing_authority.types.governmental') },
    { value: 'International', name: t('counsellors.edit.licensing_authority.types.international') },
    { value: 'Religious', name: t('counsellors.edit.licensing_authority.types.religious') },
    { value: 'Other', name: t('counsellors.edit.licensing_authority.types.other') },
])
const licenseTypeOptions = computed(() => [
    { value: 'Number', name: t('counsellors.edit.licensing_authority.license_types.number') },
    { value: 'File', name: t('counsellors.edit.licensing_authority.license_types.file') },
    { value: 'Both', name: t('counsellors.edit.licensing_authority.license_types.both') },
])

const backendPhone = ref('')
const code = ref('')
const phoneNumber = ref('')
const loading = ref(false)
const licensingAuthorityData = ref({
    name: '',
    about: '',
    type: '',
    licenseType: '',
    country: '',
    phone: '',
    other: '',
    email: '',
})
const licensingAuthorityErrors = ref({
    name: '',
    about: '',
    type: '',
    licenseType: '',
    country: '',
    phone: '',
    other: '',
    email: '',
})

watch(() => licensingAuthorityData.value.name, () => {
    if (
        licensingAuthorityData.value.name?.length &&
        licensingAuthorityErrors.value.name?.length
    ) clearError(licensingAuthorityErrors, 'name')
})
watch(
    () => code.value,
    () => {
        setBackEndPhoneNumber()

        clearError(licensingAuthorityErrors, 'phone')
    }
)
watch(
    () => phoneNumber.value,
    () => {
        setBackEndPhoneNumber()

        clearError(licensingAuthorityErrors, 'phone')
    }
)

function setBackEndPhoneNumber() {
    backendPhone.value = `${code.value}${phoneNumber.value}`
}

function closeModal() {
    clearCaseData()
    emits('closeModal')
}
 
function clearCaseData() {
    licensingAuthorityData.value.name = ''
    licensingAuthorityData.value.description = ''
}
  
async function createLicensingAuthory() {

    if (
        !(code.value) &&
        !(phoneNumber.value)
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.edit.licensing_authority.contact_required'),
            type: 'failed',
        })
        return
    }
    
    if (
        !(licensingAuthorityData.value.name?.trim())
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.edit.licensing_authority.name_required'),
            type: 'failed',
        })
        return
    }
    
    if (
        !(licensingAuthorityData.value.type?.trim())
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.edit.licensing_authority.type_required'),
            type: 'failed',
        })
        return
    }

    if (
        !licensingAuthorityData.value.type
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.edit.licensing_authority.type_select'),
            type: 'failed',
        })
        return
    }

    if (
        licensingAuthorityData.value.type == 'OTHER'
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.edit.licensing_authority.type_other'),
            type: 'failed',
        })
        return
    }

    // admin page
    // add more info to licensing authority badge on consellor verification modal

    loading.value = true

    const addedbyData = {}

    if (props.addedbyId) {
        addedbyData['addedbyType'] = props.addedbyType
        addedbyData['addedbyId'] = props.addedbyId
    }
    
    licensingAuthorityData.value.phone = backendPhone.value

    await axios
    .post(route(`licensing_authorities.create`), {
        ...addedbyData,
        ...licensingAuthorityData.value
    })
    .then((res) => {
        console.log(res)
        emits('afterCreating', res.data.licensingAuthority)
        closeModal()
    })
    .catch((err) => {
        console.log(err)
        if (err.response?.status == 422) {
            setErrorData(licensingAuthorityErrors, err.response.data.errors, ['name', 'description'])
            return
        }
        if (err.response?.data?.message) {
            setFailedAlertData({
                message: err.response.data.message,
            })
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
</script>

<template>
    
    <Modal
        :show="show"
        @close="closeModal"
    >
        <div class="p-4">

            <div class="w-full mt-2 mb-4">
                <div
                    class="w-fit mx-auto text-2xl font-bold bg-gradient-to-r from-gray-800 to-gray-500 bg-clip-text text-transparent mb-2"
                >{{ t('counsellors.edit.licensing_authority.title') }}</div>
                <hr>
            </div>
            
            <div class="overflow-hidden overflow-y-auto h-[80vh]">
                <FormLoader class="mx-auto" :show="loading" :text="t('counsellors.edit.licensing_authority.creating')"/>
                <form 
                    @submit.prevent="createLicensingAuthory"
                >

                    <div class="mt-4 mx-auto max-w-[400px]">
                        <InputLabel for="name" :value="t('counsellors.edit.licensing_authority.name')" />

                        <TextInput
                            id="name"
                            type="text"
                            class="mt-1 block w-full"
                            v-model="licensingAuthorityData.name"
                            autofocus
                            required
                        />

                        <InputError class="mt-2" :message="licensingAuthorityErrors.name" />
                    </div>

                    <div class="mt-4 mx-auto max-w-[400px]">
                        <InputLabel for="about" :value="t('counsellors.edit.licensing_authority.about')" />

                        <TextBox
                            id="about"
                            class="mt-1 block w-full"
                            v-model="licensingAuthorityData.about"
                        />

                        <InputError class="mt-2" :message="licensingAuthorityErrors.about" />
                    </div>

                    <div class="mt-4 mx-auto max-w-[400px]">
                        <InputLabel for="type" :value="t('counsellors.edit.licensing_authority.type')" />

                        <Select
                            id="type"
                            class="mt-1 block w-full"
                            v-model="licensingAuthorityData.type"
                            autocomplete="type"
                            :options="typeOptions"
                            :default-option="t('counsellors.edit.licensing_authority.select_type')"
                            required
                        />

                        <TextInput
                            v-if="licensingAuthorityData.type == 'OTHER'"
                            id="other"
                            type="text"
                            class="mt-1 block w-full"
                            v-model="licensingAuthorityData.other"
                            :required="licensingAuthorityData.type == 'OTHER'"
                        />

                        <InputError class="mt-2" :message="licensingAuthorityErrors.type" />
                    </div>

                    <div class="mt-4 mx-auto max-w-[400px]">
                        <InputLabel for="licenseType" :value="t('counsellors.edit.licensing_authority.license_type')" />

                        <Select
                            id="licenseType"
                            class="mt-1 block w-full"
                            v-model="licensingAuthorityData.licenseType"
                            autocomplete="licenseType"
                            :options="licenseTypeOptions"
                            :default-option="t('counsellors.edit.licensing_authority.select_license_type')"
                            required
                        />

                        <div class="mt-2 text-xs text-gray-500">
                            {{ t('counsellors.edit.licensing_authority.license_type_hint') }}
                        </div>
                        <InputError class="mt-2" :message="licensingAuthorityErrors.licenseType" />
                    </div>

                    <div class="mt-4 mx-auto max-w-[400px]">
                        <InputLabel for="country" :value="t('counsellors.edit.licensing_authority.country')" />

                        <CountrySelect
                            v-model="licensingAuthorityData.country"
                            input-id="country"
                            class="mt-1 block w-full"
                            :placeholder="t('counsellors.edit.licensing_authority.country_placeholder')"
                            :aria-label="t('counsellors.edit.licensing_authority.country')"
                        />

                        <InputError class="mt-2" :message="licensingAuthorityErrors.country" />
                    </div>

                    <div class="w-full mt-4 mx-auto max-w-[400px]">
                        <InputLabel for="email" :value="t('counsellors.edit.licensing_authority.email')" />

                        <TextInput
                            id="email"
                            type="email"
                            class="mt-1 block w-full"
                            v-model="licensingAuthorityData.email"
                        />

                        <InputError class="mt-2" :message="licensingAuthorityErrors.email" />
                    </div>

                    <div class="w-full my-4 mx-auto max-w-[400px]">
                        <InputLabel for="phone" :value="t('counsellors.edit.licensing_authority.phone')" />
                        <div class="flex justify-start items-center">
                        <TextInput
                            type="text"
                            id="code"
                            class="mt-1 block mr-2 w-[80px]"
                            placeholder="+233"
                            v-model="code"
                        />

                        <TextInput
                            type="tel"
                            id="phone"
                            :placeholder="t('counsellors.edit.contact.phone_placeholder')"
                            class="mt-1 block w-full"
                            v-model="phoneNumber"
                        />
                        </div>

                        <InputError class="mt-2" :message="licensingAuthorityErrors.phone" />
                    </div>

                    <div class="flex items-center justify-end mt-4">

                        <PrimaryButton class="ms-4" :class="{ 'opacity-25': loading }" :disabled="loading">
                            {{ t('counsellors.edit.licensing_authority.create') }}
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