<script setup>
// SCRUM-519: creating an organisation (organizations.store) -- name, registration, and what it does (provider, consumer
// or both). The person becomes its owner and lands on its dashboard, "Verification pending" until the TalkTherapy team
// verifies it. Description, email, phone and logo are added afterwards with "edit profile".
import { computed, ref, useId, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import Checkbox from '@/Components/Checkbox.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['close'])

const id = useId()
const formId = `create-organization-${id}`
const form = useForm({ name: '', legalName: '', registrationNumber: '', isProvider: false, isConsumer: false })
// Shown once they try to submit without either -- the server says the same (EnsureOrganizationDataIsValidAction).
const triedWithoutRole = ref(false)
const hasRole = computed(() => form.isProvider || form.isConsumer)

watch(() => props.show, (open) => {
    if (open) {
        form.reset()
        form.clearErrors()
        triedWithoutRole.value = false
    }
})

function close() {
    if (!form.processing) emit('close')
}

function submit() {
    if (!hasRole.value) {
        triedWithoutRole.value = true
        return
    }

    form.post(route('organizations.store'), {
        onSuccess: () => emit('close'),
    })
}
</script>

<template>
    <Modal :show="show" size="md" :title="t('organizations.create.title')" :closeable="!form.processing" padded @close="close">
        <form :id="formId" class="space-y-4" novalidate @submit.prevent="submit">
            <p class="text-sm text-gray-600">{{ t('organizations.create.intro') }}</p>

            <div>
                <InputLabel :for="`${formId}-name`" :value="t('organizations.create.name')" />
                <TextInput :id="`${formId}-name`" v-model="form.name" type="text" class="mt-1 block w-full" maxlength="255" required autofocus />
                <InputError class="mt-2" :message="form.errors.name" />
            </div>

            <div>
                <InputLabel :for="`${formId}-legal`" :value="t('organizations.create.legal_name')" />
                <TextInput :id="`${formId}-legal`" v-model="form.legalName" type="text" class="mt-1 block w-full" maxlength="255" />
                <InputError class="mt-2" :message="form.errors.legalName" />
            </div>

            <div>
                <InputLabel :for="`${formId}-registration`" :value="t('organizations.create.registration_number')" />
                <TextInput
                    :id="`${formId}-registration`"
                    v-model="form.registrationNumber"
                    type="text"
                    class="mt-1 block w-full"
                    maxlength="255"
                    required
                    :aria-describedby="`${formId}-registration-hint`"
                />
                <p :id="`${formId}-registration-hint`" class="mt-1 text-xs text-gray-600">{{ t('organizations.create.registration_hint') }}</p>
                <InputError class="mt-2" :message="form.errors.registrationNumber" />
            </div>

            <fieldset :aria-describedby="`${formId}-roles-hint`">
                <legend class="block font-medium text-sm text-gray-700">{{ t('organizations.create.roles') }}</legend>
                <p :id="`${formId}-roles-hint`" class="text-xs text-gray-600">{{ t('organizations.create.roles_hint') }}</p>

                <div class="mt-2 space-y-3">
                    <div class="flex items-start gap-2">
                        <Checkbox :id="`${formId}-provider`" class="mt-1" :checked="form.isProvider" @update:checked="(value) => form.isProvider = value" />
                        <div>
                            <label :for="`${formId}-provider`" class="text-sm font-medium text-gray-900">{{ t('organizations.create.provider') }}</label>
                            <p class="text-xs text-gray-600">{{ t('organizations.create.provider_hint') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-2">
                        <Checkbox :id="`${formId}-consumer`" class="mt-1" :checked="form.isConsumer" @update:checked="(value) => form.isConsumer = value" />
                        <div>
                            <label :for="`${formId}-consumer`" class="text-sm font-medium text-gray-900">{{ t('organizations.create.consumer') }}</label>
                            <p class="text-xs text-gray-600">{{ t('organizations.create.consumer_hint') }}</p>
                        </div>
                    </div>
                </div>
                <InputError class="mt-2" :message="triedWithoutRole && !hasRole ? t('organizations.create.pick_a_role') : (form.errors.isProvider || form.errors.isConsumer)" />
            </fieldset>

            <p class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ t('organizations.create.verification_note') }}</p>

            <InputError :message="form.errors.alert" role="alert" />
        </form>

        <template #footer>
            <SecondaryButton :disabled="form.processing" @click="close">{{ t('organizations.create.cancel') }}</SecondaryButton>
            <PrimaryButton :form="formId" :busy="form.processing">{{ t('organizations.create.submit') }}</PrimaryButton>
        </template>
    </Modal>
</template>
