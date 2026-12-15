<script setup>
// SCRUM-522 (UI-13): a counsellor's own settings, apart from their public profile (Show.vue) -- Profile and pricing,
// Verification (#verification; a reminder email's ?verify=1 opens the form), Payouts (#payouts) and Account (delete).
// Only its counsellor reaches it (CounsellorController::settings, GetOwnCounsellorForSettingsAction).
import { watch } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Alert from '@/Components/Alert.vue';
import useAlert from '@/Composables/useAlert';
import CounsellorProfileSettingsSection from './Partials/CounsellorProfileSettingsSection.vue';
import CounsellorVerificationSection from './Partials/CounsellorVerificationSection.vue';
import CounsellorPayoutsSection from './Partials/CounsellorPayoutsSection.vue';
import CounsellorDeleteSection from './Partials/CounsellorDeleteSection.vue';
import { t } from '@/Support/i18n';

defineProps({
    counsellor: {
        type: Object,
        required: true,
    },
    counsellorCreationStep: {
        type: Number,
        default: 1,
    },
    payoutOverview: {
        type: Object,
        default: null,
    },
});

const { alertData, clearAlertData, setAlertData } = useAlert();

function showAlert({ type, message }) {
    setAlertData({ show: true, type, message });
}

// What the edit dialogs' requests were refused for (they don't all show it themselves), as the profile page did.
watch(
    () => usePage().props.errors,
    (errors) => {
        const message = Object.values(errors ?? {}).filter(Boolean).join('\n');
        if (message) showAlert({ type: 'failed', message });
    },
    // One flashed on arrival (a refused contact-email verification link) shows too.
    { immediate: true },
);

const sections = [
    { id: 'profile', label: () => t('counsellors.settings.profile.title') },
    { id: 'verification', label: () => t('counsellors.settings.verification.title') },
    { id: 'payouts', label: () => t('counsellors.profile.payouts.title') },
    { id: 'account', label: () => t('counsellors.settings.account.title') },
];

const linkClass = 'inline-flex min-h-[44px] items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2';
</script>

<template>
    <Head :title="t('counsellors.settings.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ t('counsellors.settings.title') }}</h2>
        </template>

        <div class="mx-auto w-full max-w-3xl space-y-6 px-4 py-8">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-gray-600">{{ t('counsellors.settings.intro') }}</p>
                <Link :href="route('counsellor.show', { counsellorId: counsellor.id })" :class="linkClass">
                    {{ t('counsellors.settings.view_profile') }}
                </Link>
            </div>

            <nav :aria-label="t('counsellors.settings.sections')">
                <ul class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                    <li v-for="section in sections" :key="section.id">
                        <a :href="`#${section.id}`" class="font-medium text-blue-700 underline">{{ section.label() }}</a>
                    </li>
                </ul>
            </nav>

            <CounsellorProfileSettingsSection :counsellor="counsellor" @alert="showAlert" />
            <CounsellorVerificationSection :counsellor="counsellor" :counsellor-creation-step="counsellorCreationStep" @alert="showAlert" />
            <CounsellorPayoutsSection :counsellor-id="counsellor.id" :payout-overview="payoutOverview" @alert="showAlert" />
            <CounsellorDeleteSection :counsellor-id="counsellor.id" />
        </div>
    </AuthenticatedLayout>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
