<script setup>
// SCRUM-508: "Add a ..." for PreferencePicker -- a case, language, religion or profession that isn't listed yet, posted
// to the kind's create route (Support/preferencePicker.js). `addedby` ({ type, id }) records who added it when it isn't
// the signed-in user themselves (a counsellor's own profile adds as that Counsellor); the server checks it's theirs.
// The new item is emitted as `added`; the parent hands it to the picker (picker.added(item)) and closes this.
// Replaces CreateCaseModal, CreateLanguageModal, CreateReligionModal and CreateProfessionModal.
import { computed, ref, useId, watch } from 'vue'
import Modal from './Modal.vue'
import InputLabel from './InputLabel.vue'
import InputError from './InputError.vue'
import TextInput from './TextInput.vue'
import TextBox from './TextBox.vue'
import PrimaryButton from './PrimaryButton.vue'
import SecondaryButton from './SecondaryButton.vue'
import { t } from '@/Support/i18n'
import { PICKER_KINDS, createPayload } from '@/Support/preferencePicker'

const props = defineProps({
    show: { type: Boolean, default: false },
    // cases | languages | religions | professions
    kind: { type: String, default: 'cases', validator: (value) => !!PICKER_KINDS[value]?.createRoute },
    // What was typed in the picker's search, to start from.
    initialName: { type: String, default: '' },
    addedby: { type: Object, default: null },
})

const emit = defineEmits(['close', 'added'])

// Literal keys, so the key checks find them.
const THING = {
    cases: () => t('ui.picker.kinds.cases.one'),
    languages: () => t('ui.picker.kinds.languages.one'),
    religions: () => t('ui.picker.kinds.religions.one'),
    professions: () => t('ui.picker.kinds.professions.one'),
}

const uid = useId()
const nameId = `${uid}-name`
const detailId = `${uid}-detail`

const name = ref('')
const detail = ref('')
const saving = ref(false)
const errors = ref({ name: '', detail: '', message: '' })

const detailLabel = computed(() => PICKER_KINDS[props.kind].detail === 'description'
    ? t('ui.picker.add_dialog.description')
    : t('ui.picker.add_dialog.about'))

watch(() => props.show, (open) => {
    if (!open) return
    name.value = props.initialName ?? ''
    detail.value = ''
    errors.value = { name: '', detail: '', message: '' }
}, { immediate: true })

watch(name, () => { if (errors.value.name) errors.value.name = '' })

const firstOf = (value) => Array.isArray(value) ? value[0] : (value ?? '')

async function save() {
    const config = PICKER_KINDS[props.kind]
    saving.value = true
    errors.value = { name: '', detail: '', message: '' }

    await axios.post(route(config.createRoute), createPayload(props.kind, { name: name.value, detail: detail.value, addedby: props.addedby }))
        .then((res) => emit('added', res.data[config.response]))
        .catch((err) => {
            const fields = err.response?.status == 422 ? err.response.data?.errors : null
            if (fields) {
                errors.value.name = firstOf(fields.name)
                errors.value.detail = firstOf(fields[config.detail])
                if (errors.value.name || errors.value.detail) return
            }
            // A refusal (e.g. not allowed to add one) comes with only a message.
            errors.value.message = err.response?.status == 422
                ? (err.response.data?.message ?? t('ui.picker.add_dialog.failed'))
                : t('ui.picker.add_dialog.try_later')
        })
        .finally(() => { saving.value = false })
}
</script>

<template>
    <Modal :show="show" size="sm" :title="t('ui.picker.add_dialog.title', { thing: THING[kind]() })" @close="emit('close')">
        <form v-if="show" class="p-4 sm:p-6" @submit.prevent="save">
            <p class="text-sm text-gray-600">{{ t('ui.picker.add_dialog.intro') }}</p>

            <div class="mt-4">
                <InputLabel :for="nameId" :value="t('ui.picker.add_dialog.name')" />
                <TextInput :id="nameId" v-model="name" type="text" class="mt-1 block w-full" required autofocus />
                <InputError class="mt-2" :message="errors.name" />
            </div>

            <div class="mt-4">
                <InputLabel :for="detailId" :value="detailLabel" />
                <TextBox :id="detailId" v-model="detail" class="mt-1 block w-full" />
                <InputError class="mt-2" :message="errors.detail" />
            </div>

            <p v-if="errors.message" class="mt-4 text-sm text-red-700" role="alert">{{ errors.message }}</p>

            <div class="mt-6 flex flex-wrap justify-end gap-2">
                <SecondaryButton type="button" :disabled="saving" @click="emit('close')">{{ t('ui.picker.add_dialog.cancel') }}</SecondaryButton>
                <PrimaryButton :busy="saving">{{ saving ? t('ui.picker.add_dialog.adding') : t('ui.picker.add_dialog.add') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
