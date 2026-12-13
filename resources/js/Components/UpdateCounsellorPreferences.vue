<script setup>
// The counsellor's cases, languages and religions. SCRUM-508: one PreferencePicker each (the preferences page's), the
// saved ones chosen to start with; a case, language or religion that isn't listed is added as this Counsellor
// (AddPreferenceItemModal). Every list is sent as it stands, so removing the last one clears that kind.
import useModal from "@/Composables/useModal";
import { useForm } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";
import FormLoader from "./FormLoader.vue";
import PrimaryButton from "./PrimaryButton.vue";
import Modal from "./Modal.vue";
import InputError from "./InputError.vue";
import PreferencePicker from "./PreferencePicker.vue";
import AddPreferenceItemModal from "./AddPreferenceItemModal.vue";
import { sameIds } from "@/Support/preferencePicker";
import { t } from "@/Support/i18n";

const { modalData, closeModal } = useModal()

const updateForm = useForm({
    selectedCases: [],
    selectedLanguages: [],
    selectedReligions: [],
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

const chosen = ref({ cases: [], languages: [], religions: [] })
const pickers = {}
const adding = ref({ open: false, kind: 'cases', name: '' })
const loading = ref(false)

const saved = () => ({
    cases: props.counsellor?.cases ?? [],
    languages: props.counsellor?.languages ?? [],
    religions: props.counsellor?.religions ?? [],
})

const formDataChanged = computed(() => {
    const was = saved()

    return Object.keys(chosen.value).some((kind) => !sameIds(chosen.value[kind], was[kind]))
})

watch(
    () => props.show,
    () => {
        modalData.value.show = props.show

        if (props.show) setUpdateData()
    }
)

function setUpdateData() {
    const was = saved()
    chosen.value = { cases: [...was.cases], languages: [...was.languages], religions: [...was.religions] }
    updateForm.clearErrors()
}

function closeThisModal() {
    updateForm.reset()
    adding.value.open = false
    emits('closeModal')
    closeModal()
}

function updateCounsellor() {
    if (!formDataChanged.value) return

    updateForm.selectedCases = chosen.value.cases.map((item) => item.id)
    updateForm.selectedLanguages = chosen.value.languages.map((item) => item.id)
    updateForm.selectedReligions = chosen.value.religions.map((item) => item.id)

    updateForm.post(route(`counsellor.update`, { counsellorId: props.counsellor?.id }), {
        preserveScroll: true,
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

function startAdding(kind, name) {
    adding.value = { open: true, kind, name }
}

function addedNew(item) {
    pickers[adding.value.kind]?.added(item)
    adding.value.open = false
}

// Literal keys, so the key checks find them.
const SECTIONS = computed(() => [
    { kind: 'cases', title: t('profile.pickers.cases.title'), intro: t('profile.pickers.cases.intro'), error: updateForm.errors.selectedCases },
    { kind: 'languages', title: t('profile.pickers.languages_spoken.title'), intro: t('profile.pickers.languages_spoken.intro'), error: updateForm.errors.selectedLanguages },
    { kind: 'religions', title: t('profile.pickers.religions.title'), intro: t('profile.pickers.religions.intro'), error: updateForm.errors.selectedReligions },
])
</script>

<template>
    <Modal
        :show="modalData.show"
        :title="t('counsellors.edit.title')"
        @close="closeThisModal"
    >
        <div class="p-4">

            <FormLoader class="top-14 mx-auto" :show="loading" :text="t('counsellors.edit.preferences.updating')"/>
            <form class="space-y-4" @submit.prevent="updateCounsellor">
                <section
                    v-for="section in SECTIONS"
                    :key="section.kind"
                    class="rounded-lg border border-gray-200 bg-white p-4 sm:p-6"
                    :aria-labelledby="`counsellor-preferences-${section.kind}`"
                >
                    <h3 :id="`counsellor-preferences-${section.kind}`" class="text-lg font-medium text-gray-900">{{ section.title }}</h3>
                    <p class="mt-1 mb-4 text-sm text-gray-600">{{ section.intro }}</p>
                    <PreferencePicker
                        v-if="modalData.show"
                        :ref="(el) => { pickers[section.kind] = el }"
                        v-model="chosen[section.kind]"
                        :kind="section.kind"
                        can-add
                        @add="(name) => startAdding(section.kind, name)"
                    />
                    <InputError class="mt-2" :message="section.error" />
                </section>

                <InputError :message="updateForm.errors.alert" />

                <div class="flex items-center justify-end">
                    <PrimaryButton :busy="loading" :disabled="!formDataChanged">
                        {{ t('counsellors.edit.update') }}
                    </PrimaryButton>
                </div>
            </form>
        </div>
    </Modal>

    <AddPreferenceItemModal
        :show="adding.open"
        :kind="adding.kind"
        :initial-name="adding.name"
        :addedby="{ type: 'Counsellor', id: counsellor?.id }"
        @close="adding.open = false"
        @added="addedNew"
    />
</template>
