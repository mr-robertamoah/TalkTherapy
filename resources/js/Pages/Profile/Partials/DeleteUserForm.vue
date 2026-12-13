<script setup>
import CardActions from '@/Components/CardActions.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import TextInput from '@/Components/TextInput.vue';
import SetPasswordPointer from '@/Components/SetPasswordPointer.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import usePasswordSet from '@/Composables/usePasswordSet';
import { t } from '@/Support/i18n';

const passwordSet = usePasswordSet();

const confirmingUserDeletion = ref(false);
const passwordInput = ref(null);

const form = useForm({
    password: '',
});

const confirmUserDeletion = () => {
    confirmingUserDeletion.value = true;

    nextTick(() => passwordInput.value.focus());
};

const deleteUser = () => {
    if (form.processing) return;

    form.delete(route('profile.destroy'), {
        preserveScroll: true,
        onSuccess: () => closeModal(),
        onError: () => passwordInput.value?.focus(),
        onFinish: () => form.reset(),
    });
};

const closeModal = () => {
    confirmingUserDeletion.value = false;

    form.reset();
};
</script>

<template>
    <section class="space-y-6">
        <header>
            <h2 class="text-lg font-medium text-gray-900">{{ t('profile.delete.title') }}</h2>

            <p class="mt-1 text-sm text-gray-600">
                {{ t('profile.delete.intro_start') }} <Link :href="route('profile.your-data')" class="underline text-gray-800 hover:text-gray-900">{{ t('profile.delete.intro_link') }}</Link>
                {{ t('profile.delete.intro_end') }}
            </p>
            <!-- SCRUM-455: closing asks for the password, which an account made with Google may not have. -->
            <SetPasswordPointer v-if="!passwordSet" class="mt-4" :action="t('profile.password_pointer.actions.close_account')" />
            <CardActions v-else>
                <DangerButton @click="confirmUserDeletion">{{ t('profile.delete.button') }}</DangerButton>
            </CardActions>
        </header>


        <!-- SCRUM-538: on the shared confirmation, with the password it needs in its body. -->
        <ConfirmDialog
            :show="confirmingUserDeletion"
            :title="t('profile.delete.confirm_title')"
            :message="t('profile.delete.confirm_body')"
            :confirm-label="t('profile.delete.button')"
            :cancel-label="t('profile.common.cancel')"
            :busy="form.processing"
            :error="form.errors.alert"
            @confirm="deleteUser"
            @cancel="closeModal"
        >
            <div class="mt-4">
                <InputLabel for="password" :value="t('profile.delete.password_prompt')" />

                <TextInput
                    id="password"
                    ref="passwordInput"
                    v-model="form.password"
                    type="password"
                    class="mt-1 block w-full sm:w-3/4"
                    autocomplete="current-password"
                    :aria-invalid="form.errors.password ? 'true' : undefined"
                    aria-describedby="delete-account-password-error"
                    @keyup.enter="deleteUser"
                />

                <InputError id="delete-account-password-error" :message="form.errors.password" class="mt-2" />
            </div>
        </ConfirmDialog>
    </section>
</template>
