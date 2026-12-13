<script setup>
import useAlert from "@/Composables/useAlert";
import useModal from "@/Composables/useModal";
import { useForm } from "@inertiajs/vue3";
import { ref, watch, watchEffect } from "vue";
import Alert from "./Alert.vue";
import FormLoader from "./FormLoader.vue";
import InputLabel from "./InputLabel.vue";
import TextInput from "./TextInput.vue";
import InputError from "./InputError.vue";
import PrimaryButton from "./PrimaryButton.vue";
import Modal from "./Modal.vue";
import PreferencePicker from "./PreferencePicker.vue";
import AddPreferenceItemModal from "./AddPreferenceItemModal.vue";
import TextBox from "./TextBox.vue";
import { t } from "@/Support/i18n";

const { modalData, closeModal } = useModal()
const { alertData, setAlertData, clearAlertData } = useAlert()

const updateForm = useForm({
    name: '',
    about: '',
    professionId: null,
})

const emits = defineEmits(['closeModal'])

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    counsellor: {
        default: null,
    },
})

const loading = ref(false)
const formDataChanged = ref(false)
// SCRUM-508: the profession, as the one item a PreferencePicker with a max of one holds; updateForm.professionId keeps
// its id. Taking it off and saving leaves the saved one (the server only sets a profession, never clears it).
const chosenProfession = ref([])
const professionPicker = ref(null)
const addingProfession = ref({ open: false, name: '' })

watch(chosenProfession, (chosen) => { updateForm.professionId = chosen[0]?.id ?? null })

function addedProfession(item) {
    professionPicker.value?.added(item)
    addingProfession.value.open = false
}

watch(
    () => props.show,
    () => {
        modalData.value.show = props.show

        if (props.show) setUpdateData()
    }
)
watchEffect(() => {
    formDataChanged.value = false

    if (updateForm.about && updateForm.about !== props.counsellor.about) {
        updateForm.clearErrors('about')
        return formDataChanged.value = true
    }
    
    if (updateForm.name && updateForm.name !== props.counsellor.name) {
        updateForm.clearErrors('name')
        return formDataChanged.value = true
    }
    
    if (updateForm.professionId && updateForm.professionId !== props.counsellor.profession?.id) {
        updateForm.clearErrors('professionId')
        return formDataChanged.value = true
    }
})

function closeThisModal() {
    resetUpdateData()
    emits('closeModal')
    closeModal()
}
 
function updateCounsellor() { 
    
    if (thereIsNoData()) {
        setAlertData({
            show: true,
            type: 'failed',
            message: t('counsellors.edit.nothing_to_update')
        })
        return
    }

    updateForm.post(route(`counsellor.update`, { counsellorId: props.counsellor?.id}), {
        onSuccess: () => {
            closeThisModal()
        },
        onBefore: () => {
            loading.value = true
        },
        onFinish: () => {
            loading.value = false
        },
    })
}

function setUpdateData() {
    chosenProfession.value = props.counsellor?.profession ? [props.counsellor.profession] : []

    if (props.counsellor?.name)
        updateForm.name = props.counsellor.name

    if (props.counsellor?.about)
        updateForm.about = props.counsellor.about
}

function resetUpdateData() {
    updateForm.reset(
        'name', 'about', 'professionId'
    )
    addingProfession.value.open = false
}

function thereIsNoData() {
    if (
        updateForm.name !== props.counsellor?.name ||
        updateForm.about !== props.counsellor?.about ||
        (updateForm.professionId && updateForm.professionId !== props.counsellor?.profession?.id)
    ) return false

    return true
}
</script>

<template>
    <Modal
        :show="modalData.show"
        :title="t('counsellors.edit.title')"
        @close="closeThisModal"
    >
        <div class="p-4">

            <FormLoader class="top-14 mx-auto" :show="loading" :text="t('counsellors.edit.information.updating')"/>
            <div class="p-2">
                <form 
                    @submit.prevent="updateCounsellor"
                >
                    <div class="w-full mx-auto max-w-[700px] bg-gray-200 sm:rounded-lg p-6 mt-4">
                        <div class="w-full capitalize mt-4 mb-1 text-lg font-medium text-gray-900">{{ t('counsellors.edit.information.title') }}</div>
                        <div class="w-full mt-4 mx-auto max-w-[400px]">
                            <InputLabel for="name" :value="t('counsellors.edit.information.name')" />

                            <TextInput
                                id="name"
                                type="text"
                                class="mt-1 block w-full"
                                v-model="updateForm.name"
                                autofocus
                            />

                            <div class="mt-2 text-xs text-gray-500">
                                {{
                                    $page.props.auth.user?.fullName
                                        ? t('counsellors.edit.information.name_optional')
                                        : t('counsellors.edit.information.name_required')
                                }}
                            </div>
                            <InputError class="mt-2" :message="updateForm.errors.name" />
                        </div>

                        <div class="w-full my-4 mx-auto max-w-[400px]">
                            <InputLabel for="about" :value="t('counsellors.edit.information.about')" />

                            <TextBox
                                id="about"
                                class="mt-1 block w-full"
                                v-model="updateForm.about"
                            />

                            <div class="mt-2 text-xs text-gray-500">{{ t('counsellors.edit.information.about_hint') }}</div>
                            <InputError class="mt-2" :message="updateForm.errors.about" />
                        </div>
                    </div>

                    <section class="w-full mt-4 mx-auto max-w-[700px] bg-gray-200 sm:rounded-lg p-4 sm:p-6" aria-labelledby="counsellor-information-profession">
                        <h3 id="counsellor-information-profession" class="text-lg font-medium text-gray-900">{{ t('profile.pickers.professions.title') }}</h3>
                        <p class="mt-1 mb-4 text-sm text-gray-600">{{ t('profile.pickers.professions.intro') }}</p>
                        <PreferencePicker
                            v-if="modalData.show"
                            ref="professionPicker"
                            v-model="chosenProfession"
                            kind="professions"
                            :max="1"
                            can-add
                            @add="(name) => addingProfession = { open: true, name }"
                        />
                        <p class="mt-3 text-xs text-gray-600">{{ t('profile.pickers.professions.no_removal') }}</p>
                        <InputError class="mt-2" :message="updateForm.errors.professionId" />
                    </section>

                    <div class="w-full flex items-center justify-end mt-4">

                        <PrimaryButton class="ms-4" :busy="loading" :disabled="!formDataChanged">
                            {{ t('counsellors.edit.update') }}
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </div>
    </Modal>

    <AddPreferenceItemModal
        :show="addingProfession.open"
        kind="professions"
        :initial-name="addingProfession.name"
        :addedby="{ type: 'Counsellor', id: counsellor?.id }"
        @close="addingProfession.open = false"
        @added="addedProfession"
    />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>