<script setup>
import CardActions from '@/Components/CardActions.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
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
    form.delete(route('profile.destroy'), {
        preserveScroll: true,
        onSuccess: () => closeModal(),
        onError: () => passwordInput.value.focus(),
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


        <Modal :show="confirmingUserDeletion" @close="closeModal">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900">
                    {{ t('profile.delete.confirm_title') }}
                </h2>

                <p class="mt-1 text-sm text-gray-600">
                    {{ t('profile.delete.confirm_body') }}
                </p>

                <div class="mt-6">
                    <InputLabel for="password" :value="t('profile.delete.password')" class="sr-only" />

                    <TextInput
                        id="password"
                        ref="passwordInput"
                        v-model="form.password"
                        type="password"
                        class="mt-1 block w-3/4"
                        :placeholder="t('profile.delete.password')"
                        @keyup.enter="deleteUser"
                    />

                    <InputError :message="form.errors.password" class="mt-2" />
                </div>

                <div class="mt-6 flex justify-end">
                    <SecondaryButton @click="closeModal"> {{ t('profile.common.cancel') }} </SecondaryButton>

                    <DangerButton
                        class="ms-3"
                        :class="{ 'opacity-25': form.processing }"
                        :disabled="form.processing"
                        @click="deleteUser"
                    >
                        {{ t('profile.delete.button') }}
                    </DangerButton>
                </div>
            </div>
        </Modal>
    </section>
</template>
