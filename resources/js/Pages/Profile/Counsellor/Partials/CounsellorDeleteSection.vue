<script setup>
// SCRUM-522 (UI-13): the counsellor settings page's Account section -- deleting the counsellor profile (SCRUM-134), on
// the shared confirmation with the password it needs (SCRUM-538). A refusal (`alert`) shows in the dialog, a wrong
// password under the field.
import { ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import PageSection from '@/Components/PageSection.vue';
import DangerButton from '@/Components/DangerButton.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    counsellorId: {
        type: [Number, String],
        required: true,
    },
});

const confirming = ref(false);
const deleteForm = useForm({ password: '' });
const passwordInput = ref(null);

function close() {
    if (deleteForm.processing) return;
    confirming.value = false;
    deleteForm.reset();
    deleteForm.clearErrors();
}

function deleteCounsellor() {
    if (deleteForm.processing) return;

    deleteForm.delete(route('counsellor.delete', { counsellorId: props.counsellorId }), {
        preserveScroll: true,
        onSuccess: () => {
            confirming.value = false;
        },
        onError: () => {
            passwordInput.value?.focus();
        },
        onFinish: () => {
            deleteForm.reset();
        },
    });
}
</script>

<template>
    <PageSection id="account" class="scroll-mt-4" :title="t('counsellors.settings.account.title')">
        <p class="text-sm text-gray-600">{{ t('counsellors.profile.delete.intro') }}</p>
        <div class="mt-4 flex justify-end">
            <DangerButton @click="confirming = true">{{ t('counsellors.profile.delete.button') }}</DangerButton>
        </div>
    </PageSection>

    <ConfirmDialog
        :show="confirming"
        :title="t('counsellors.profile.delete.dialog_title')"
        :message="t('counsellors.profile.delete.confirm')"
        :confirm-label="t('counsellors.profile.delete.delete')"
        :cancel-label="t('counsellors.profile.delete.cancel')"
        :busy="deleteForm.processing"
        :error="deleteForm.errors.alert"
        @confirm="deleteCounsellor"
        @cancel="close"
    >
        <div class="mt-4">
            <InputLabel for="deletePassword" :value="t('counsellors.profile.delete.password_label')" />
            <TextInput
                id="deletePassword"
                ref="passwordInput"
                v-model="deleteForm.password"
                type="password"
                class="mt-1 block w-full"
                autocomplete="current-password"
                :aria-invalid="deleteForm.errors.password ? 'true' : undefined"
                aria-describedby="delete-counsellor-password-error"
                @keyup.enter="deleteCounsellor"
            />
            <InputError id="delete-counsellor-password-error" :message="deleteForm.errors.password" class="mt-2" />
        </div>
    </ConfirmDialog>
</template>
