<script setup>
// SCRUM-522 (UI-13): the verification request form (moved from the profile page): the requirements, a national ID
// (number or a copy) and a licence from a licensing authority. Checks what it can before sending; the server checks
// the same (VerifyCounsellorRequest). Problems go out as `alert`s.
import { ref } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import Modal from '@/Components/Modal.vue';
import CounsellorCreationSteps from '@/Components/CounsellorCreationSteps.vue';
import FormLoader from '@/Components/FormLoader.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RequirementStatus from '@/Components/RequirementStatus.vue';
import TextInput from '@/Components/TextInput.vue';
import LicenseAuthoritySection from '../LicenseAuthoritySection.vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    counsellor: {
        type: Object,
        required: true,
    },
});

const emit = defineEmits(['close', 'alert']);

const verifyForm = useForm({
    nationalIdFile: null,
    nationalIdNumber: '',
    licenseFile: null,
    licenseNumber: '',
    licensingAuthorityId: null,
});
const nationalIdInput = ref(null);
// SCRUM-301: the selected licensing authority's licence type (FILE, NUMBER or BOTH).
const licenseType = ref(null);

// What an unmet requirement says (each key literal, so the key checks find them).
const MISSING = {
    needs_gender: () => t('counsellors.profile.verify.needs_gender'),
    needs_contact: () => t('counsellors.profile.verify.needs_contact'),
    needs_email_verified: () => t('counsellors.profile.verify.needs_email_verified'),
    needs_national_id: () => t('counsellors.profile.verify.needs_national_id'),
    needs_authority: () => t('counsellors.profile.verify.needs_authority'),
    needs_licence_both: () => t('counsellors.profile.verify.needs_licence_both'),
    needs_licence_file: () => t('counsellors.profile.verify.needs_licence_file'),
    needs_licence_number: () => t('counsellors.profile.verify.needs_licence_number'),
};

function changeFile(e) {
    if (e.target.files?.length) {
        verifyForm.nationalIdFile = e.target.files[0];
        nationalIdInput.value.value = '';
    }
}

function setLicence(data) {
    verifyForm.licensingAuthorityId = data.licensingAuthorityId;
    verifyForm.licenseNumber = data.number;
    verifyForm.licenseFile = data.file;
    licenseType.value = data.licenseType;
}

// The first unmet requirement's message key, or null.
function missingRequirement() {
    if (!usePage().props.auth.user?.gender) return 'needs_gender';
    if (!props.counsellor.email && !props.counsellor.phone) return 'needs_contact';
    if (!props.counsellor.emailVerified) return 'needs_email_verified';
    if (!verifyForm.nationalIdFile && !verifyForm.nationalIdNumber) return 'needs_national_id';
    if (!verifyForm.licensingAuthorityId) return 'needs_authority';

    // SCRUM-301: exactly what the selected authority's licence consists of -- a copy (FILE), its number (NUMBER), or both.
    const needsFile = ['FILE', 'BOTH'].includes(licenseType.value);
    const needsNumber = ['NUMBER', 'BOTH'].includes(licenseType.value);
    if ((needsFile && !verifyForm.licenseFile) || (needsNumber && !verifyForm.licenseNumber)) {
        if (needsFile && needsNumber) return 'needs_licence_both';

        return needsFile ? 'needs_licence_file' : 'needs_licence_number';
    }

    return null;
}

function verifyCounsellor() {
    const missing = missingRequirement();
    if (missing) {
        emit('alert', { type: 'failed', message: MISSING[missing]() });
        return;
    }

    verifyForm.post(route('counsellor.verify', { counsellorId: props.counsellor.id }), {
        preserveScroll: true,
        onSuccess: () => {
            emit('close');
            emit('alert', { type: 'success', message: t('counsellors.profile.verify.sent') });
        },
    });
}
</script>

<template>
    <Modal :show="show" size="lg" :title="t('counsellors.profile.verify.title')" @close="emit('close')">
        <div v-if="show" class="select-none p-4">
            <div class="p-2 pb-4">
                <CounsellorCreationSteps class="mt-8 p-2" :current-step="2" />

                <div class="mt-6 font-semibold text-gray-600">{{ t('counsellors.profile.verify.requirements') }}</div>
                <div class="mt-1 text-sm text-gray-600">{{ t('counsellors.profile.verify.requirements_intro') }}</div>
                <div>
                    <FormLoader class="mx-auto" :show="verifyForm.processing" :text="t('counsellors.profile.verify.sending')" />
                    <form @submit.prevent="verifyCounsellor">
                        <div class="mb-4 mt-2 flex flex-col items-start justify-center p-2">
                            <RequirementStatus
                                :requirement="t('counsellors.profile.verify.gender')"
                                :info="t('counsellors.profile.verify.gender_info')"
                                :met="!!$page.props.auth.user?.gender"
                                class="mb-4"
                            />
                            <RequirementStatus
                                :requirement="t('counsellors.profile.verify.contact')"
                                :info="t('counsellors.profile.verify.contact_info')"
                                :met="!!counsellor.phone && !!counsellor.email"
                                class="mb-4"
                            />
                            <RequirementStatus
                                :requirement="t('counsellors.profile.verify.email')"
                                :info="t('counsellors.profile.verify.email_info')"
                                :met="!!counsellor.emailVerified"
                                class="mb-4"
                            />
                        </div>

                        <div class="mb-4 mt-2 flex flex-col items-start justify-center rounded bg-gray-200 p-2">
                            <div class="mt-1 text-sm text-gray-600">{{ t('counsellors.profile.verify.national_id') }}</div>
                            <div class="mx-auto mt-4 w-full max-w-[400px]">
                                <input id="national_id" ref="nationalIdInput" type="file" name="national_id" class="hidden" accept=".jpg,.jpeg,.png,.pdf" @change="changeFile">
                                <InputLabel for="nationalIdNumber" :value="t('counsellors.profile.verify.national_id_number')" />
                                <TextInput
                                    id="nationalIdNumber"
                                    v-model="verifyForm.nationalIdNumber"
                                    type="text"
                                    class="mt-1 block w-full"
                                    autofocus
                                />
                                <InputError class="mt-2" :message="verifyForm.errors.nationalIdNumber" />

                                <div class="my-4 flex items-center justify-end">
                                    <div v-if="verifyForm.nationalIdFile" class="mr-2 text-sm text-gray-600">{{ verifyForm.nationalIdFile.name }}</div>
                                    <PrimaryButton type="button" @click="nationalIdInput.click()">
                                        {{ verifyForm.nationalIdFile ? t('counsellors.profile.verify.change_file') : t('counsellors.profile.verify.add_file') }}
                                    </PrimaryButton>
                                </div>
                            </div>
                        </div>

                        <div class="mx-auto mt-4 w-full max-w-[700px]">
                            <LicenseAuthoritySection
                                :start="show"
                                class="rounded-sm bg-gray-200"
                                :addedby="{ type: 'Counsellor', id: counsellor.id }"
                                :errors="{ file: verifyForm.errors.licenseFile, number: verifyForm.errors.licenseNumber }"
                                @on-data="setLicence"
                            />
                        </div>

                        <div class="mt-4 flex items-center justify-end">
                            <PrimaryButton class="ms-4" :busy="verifyForm.processing">
                                {{ t('counsellors.profile.verify.send') }}
                            </PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </Modal>
</template>
