<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import Checkbox from '@/Components/Checkbox.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import Modal from '@/Components/Modal.vue';
import FormLoader from '@/Components/FormLoader.vue';
import ImageUploadField from '@/Components/ImageUploadField.vue';
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    organization: {
        type: Object,
        required: true,
    },
    show: {
        type: Boolean,
        default: false,
    },
    // SCRUM-553: only an owner changes the legal name and registration number (the server refuses anyone else).
    isOwner: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['closeModal', 'updated'])

const form = useForm(formDataFrom(props.organization))

function formDataFrom(organization) {
    return {
        name: organization.name,
        legalName: organization.legalName,
        registrationNumber: organization.registrationNumber,
        description: organization.description,
        email: organization.email,
        phone: organization.phone,
        selfApplyEnabled: organization.selfApplyEnabled,
        logo: null,
        deleteLogo: false,
    }
}

// useForm() only captures its initial argument once -- without re-syncing here, reopening this
// modal after a previous save would keep showing the pre-save values, not the freshly-updated
// organization prop (same class of staleness Show.vue's organization ref had).
watch(() => props.show, () => {
    if (props.show) {
        form.defaults(formDataFrom(props.organization))
        form.reset()
    }
})

function close() {
    if (!form.processing) emit('closeModal')
}

function submit() {
    // PHP/Laravel cannot parse a multipart body on a genuine PATCH request (a longstanding PHP
    // limitation -- $_FILES is only ever populated for POST), so form.patch() would silently
    // drop the logo file with no error at all. The fix Inertia's own docs recommend: submit as
    // POST with a spoofed _method field, which Laravel's method-override middleware reads
    // *before* handing the request to the controller, so it's still routed and validated as a
    // real PATCH -- only the file-upload mechanics differ. (Verified against a real browser
    // request; Pest's $this->patch() test helper doesn't hit this PHP-level quirk at all, which
    // is why the backend's own tests passed despite this being broken end-to-end.)
    form.transform((data) => ({ ...data, _method: 'patch' })).post(route('organizations.update', { organizationId: props.organization.id }), {
        preserveScroll: true,
        onSuccess: () => {
            emit('updated')
            emit('closeModal')
        },
    })
}
</script>

<template>
    <Modal :show="show" size="md" title="Edit Organization Profile" :closeable="!form.processing" @close="close">
        <div class="p-6">

            <FormLoader :show="form.processing" text="saving" />

            <form id="update-organization-form" @submit.prevent="submit" class="space-y-4">
                <div>
                    <InputLabel for="logo" value="Logo" />
                    <div class="mt-1">
                        <ImageUploadField
                            v-model="form.logo"
                            v-model:removed="form.deleteLogo"
                            :existing-url="organization?.logo ?? ''"
                            shape="circle"
                            :size="100"
                            label="logo"
                            input-id="organization-logo"
                            :error="form.errors.logo"
                            :disabled="form.processing"
                        />
                    </div>
                </div>

                <div>
                    <InputLabel for="name" value="Name" />
                    <TextInput id="name" type="text" class="mt-1 block w-full" v-model="form.name" />
                    <InputError class="mt-2" :message="form.errors.name" />
                </div>

                <div>
                    <InputLabel for="legalName" value="Legal Name" />
                    <TextInput id="legalName" type="text" class="mt-1 block w-full disabled:bg-gray-100 disabled:text-gray-600" v-model="form.legalName" :disabled="!isOwner" aria-describedby="organization-identity-hint" />
                    <InputError class="mt-2" :message="form.errors.legalName" />
                </div>

                <div>
                    <InputLabel for="registrationNumber" value="Registration Number" />
                    <TextInput id="registrationNumber" type="text" class="mt-1 block w-full disabled:bg-gray-100 disabled:text-gray-600" v-model="form.registrationNumber" :disabled="!isOwner" aria-describedby="organization-identity-hint" />
                    <InputError class="mt-2" :message="form.errors.registrationNumber" />
                </div>

                <p v-if="!isOwner" id="organization-identity-hint" class="text-xs text-gray-600">{{ t('organizations.identity.owner_only') }}</p>
                <p v-else-if="organization.isVerified" id="organization-identity-hint" class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                    {{ t('organizations.identity.review_warning') }}
                </p>

                <div>
                    <InputLabel for="description" value="Description" />
                    <textarea id="description" class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm" v-model="form.description" rows="3"></textarea>
                    <InputError class="mt-2" :message="form.errors.description" />
                </div>

                <div>
                    <InputLabel for="email" value="Email" />
                    <TextInput id="email" type="email" maxlength="255" class="mt-1 block w-full" v-model="form.email" aria-describedby="organization-email-hint" />
                    <p id="organization-email-hint" class="mt-1 text-xs text-gray-600">{{ t('organizations.identity.contact_email_hint') }}</p>
                    <InputError class="mt-2" :message="form.errors.email" />
                </div>

                <div>
                    <InputLabel for="phone" value="Phone" />
                    <TextInput
                        id="phone"
                        type="tel"
                        maxlength="255"
                        pattern="[0-9+\s\(\)\-\.]{7,}"
                        title="Use digits, spaces, and + - . ( ) only"
                        class="mt-1 block w-full"
                        v-model="form.phone"
                    />
                    <InputError class="mt-2" :message="form.errors.phone" />
                </div>

                <div v-if="organization.isConsumer" class="flex items-center">
                    <Checkbox id="selfApplyEnabled" :checked="form.selfApplyEnabled" @update:checked="(val) => form.selfApplyEnabled = val" />
                    <InputLabel for="selfApplyEnabled" value="Allow members to self-apply" class="ml-2" />
                </div>

                <InputError :message="form.errors.alert" role="alert" />
            </form>
        </div>

        <!-- SCRUM-520: Cancel beside Save, both always in view under the scrolling form. -->
        <template #footer>
            <SecondaryButton :disabled="form.processing" @click="close">cancel</SecondaryButton>
            <PrimaryButton form="update-organization-form" :busy="form.processing">save</PrimaryButton>
        </template>
    </Modal>
</template>
