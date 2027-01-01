<script setup>
// SCRUM-522 (UI-13): the counsellor settings page's "Profile and pricing" section (#profile) -- what visitors see on the
// public profile, one row per part, each with its edit dialog (the same dialogs the profile page had; the preferences
// one uses PreferencePicker, SCRUM-508 wave 2). Asking for the contact email to be verified is here too.
import { computed } from 'vue';
import { useForm } from '@inertiajs/vue3';
import PageSection from '@/Components/PageSection.vue';
import ProfileEditButton from '@/Components/ProfileEditButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import Avatar from '@/Components/Avatar.vue';
import UpdateCounsellorContact from '@/Components/UpdateCounsellorContact.vue';
import UpdateCounsellorImages from '@/Components/UpdateCounsellorImages.vue';
import UpdateCounsellorInformation from '@/Components/UpdateCounsellorInformation.vue';
import UpdateCounsellorPreferences from '@/Components/UpdateCounsellorPreferences.vue';
import UpdateCounsellorPricing from '@/Components/UpdateCounsellorPricing.vue';
import useModal from '@/Composables/useModal';
import { t } from '@/Support/i18n';
import useFormat from '@/Composables/useFormat';

const props = defineProps({
    counsellor: {
        type: Object,
        required: true,
    },
});

const emit = defineEmits(['alert']);

const { modalData, showModal, closeModal } = useModal();
// SCRUM-591: a listed rate is whole currency units (major).
const { formatMoneyMajor } = useFormat();
const isOpen = (type) => modalData.value.show && modalData.value.type === type;

// SCRUM-155: one pricing row with no therapy type is the flat rate (CounsellorPricing::isFlat()).
const pricingSummary = computed(() => {
    const pricings = props.counsellor.pricings ?? [];
    if (!pricings.length) return t('counsellors.settings.profile.pricing_empty');
    if (pricings.length === 1 && !pricings[0].therapyType) return formatMoneyMajor(pricings[0].amount, pricings[0].currency);

    return t('counsellors.settings.profile.pricing_count', { count: pricings.length });
});

const contactSummary = computed(() => [props.counsellor.phone, props.counsellor.email].filter(Boolean).join(' · ')
    || t('counsellors.profile.contact.empty'));

const preferencesSummary = computed(() => t('counsellors.settings.profile.preferences_summary', {
    cases: props.counsellor.cases?.length ?? 0,
    languages: props.counsellor.languages?.length ?? 0,
    religions: props.counsellor.religions?.length ?? 0,
}));

const rows = computed(() => [
    { key: 'update images', label: t('counsellors.settings.profile.photos'), value: props.counsellor.avatar || props.counsellor.cover ? t('counsellors.settings.profile.photos_set') : t('counsellors.settings.profile.photos_empty'), avatar: true },
    { key: 'update main', label: t('counsellors.settings.profile.about'), value: [props.counsellor.name, props.counsellor.profession?.name].filter(Boolean).join(' · ') },
    { key: 'update pricing', label: t('counsellors.settings.profile.pricing'), value: pricingSummary.value },
    { key: 'update contact', label: t('counsellors.settings.profile.contact'), value: contactSummary.value, contact: true },
    { key: 'update preferences', label: t('counsellors.settings.profile.preferences'), value: preferencesSummary.value },
]);

const emailVerificationForm = useForm({});
function requestEmailVerification() {
    emailVerificationForm.post(route('counsellor.email.verification', { counsellorId: props.counsellor.id }), {
        preserveScroll: true,
        onSuccess: () => emit('alert', { type: 'success', message: t('counsellors.settings.profile.email_verification_sent') }),
    });
}
</script>

<template>
    <PageSection id="profile" class="scroll-mt-4" :title="t('counsellors.settings.profile.title')">
        <p class="text-sm text-gray-600">{{ t('counsellors.settings.profile.intro') }}</p>

        <ul class="mt-4 divide-y divide-gray-100">
            <li v-for="row in rows" :key="row.key" class="flex flex-wrap items-center justify-between gap-3 py-3">
                <div class="flex min-w-0 flex-1 items-center gap-3">
                    <Avatar v-if="row.avatar" :src="counsellor.avatar ?? ''" :size="40" :alt="t('counsellors.profile.avatar_alt')" />
                    <div class="min-w-0">
                        <h3 class="text-sm font-semibold text-gray-900">{{ row.label }}</h3>
                        <p class="break-words text-sm text-gray-600">{{ row.value }}</p>
                        <p v-if="row.contact" class="text-xs" :class="counsellor.emailVerified ? 'text-green-700' : 'text-amber-700'">
                            {{ counsellor.emailVerified ? t('counsellors.settings.profile.email_verified') : t('counsellors.settings.profile.email_unverified') }}
                            · {{ counsellor.contactVisible ? t('counsellors.settings.profile.contact_visible') : t('counsellors.settings.profile.contact_hidden') }}
                        </p>
                    </div>
                </div>
                <div class="flex shrink-0 flex-wrap gap-2">
                    <SecondaryButton
                        v-if="row.contact && counsellor.email && !counsellor.emailVerified"
                        :busy="emailVerificationForm.processing"
                        @click="requestEmailVerification"
                    >{{ t('counsellors.profile.contact.request_email_verification') }}</SecondaryButton>
                    <ProfileEditButton
                        :aria-label="t('counsellors.settings.profile.edit', { item: row.label })"
                        @click="showModal(row.key)"
                    />
                </div>
            </li>
        </ul>
    </PageSection>

    <UpdateCounsellorImages :counsellor="counsellor" :show="isOpen('update images')" @close-modal="closeModal" />
    <UpdateCounsellorInformation :counsellor="counsellor" :show="isOpen('update main')" @close-modal="closeModal" />
    <UpdateCounsellorPricing :counsellor="counsellor" :show="isOpen('update pricing')" @close-modal="closeModal" />
    <UpdateCounsellorContact :counsellor="counsellor" :show="isOpen('update contact')" @close-modal="closeModal" />
    <UpdateCounsellorPreferences :counsellor="counsellor" :show="isOpen('update preferences')" @close-modal="closeModal" />
</template>
