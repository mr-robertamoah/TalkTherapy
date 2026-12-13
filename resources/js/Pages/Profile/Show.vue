<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DeleteUserForm from './Partials/DeleteUserForm.vue';
import UpdateAvatarForm from './Partials/UpdateAvatarForm.vue';
import UpdatePasswordForm from './Partials/UpdatePasswordForm.vue';
import TwoFactorSection from './Partials/TwoFactorSection.vue';
import GoogleSignInSection from './Partials/GoogleSignInSection.vue';
import NotificationRetentionForm from './Partials/NotificationRetentionForm.vue';
import NotificationChannelsForm from './Partials/NotificationChannelsForm.vue';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm.vue';
import VerifyEmailSection from './Partials/VerifyEmailSection.vue';
import BecomeCounsellorForm from './Partials/BecomeCounsellorForm.vue';
import TherapiesSection from './Partials/TherapiesSection.vue';
import DisplayLanguageSection from './Partials/DisplayLanguageSection.vue';
import TestimonialSection from '@/Components/TestimonialSection.vue';
import GuardianshipSection from '@/Components/GuardianshipSection.vue';
import AgeVerificationSection from '@/Components/AgeVerificationSection.vue';
import { ref, computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import HelpButton from '@/Components/HelpButton.vue';
import Card from '@/Components/Card.vue';
import useGuidedTours from '@/Composables/useGuidedTours';
import { t } from '@/Support/i18n';
import { hasLocaleChoice } from '@/Support/localeOffer';


const { PAGES } = useGuidedTours()
const props = defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
    counsellorCreationStep: {
        type: Number,
    },
    dobChangePendingApproval: {
        type: Boolean,
        default: false,
    },
    hasSubmittedAgeVerification: {
        type: Boolean,
        default: false,
    },
    // SCRUM-39 (TT-5.4d)
    notificationRetention: {
        type: Object,
        default: null,
    },
    // SCRUM-40 (TT-5.5)
    notificationChannels: {
        type: Array,
        default: null,
    },
    // SCRUM-455: null while Google sign-in is off and the account isn't connected.
    googleSignIn: {
        type: Object,
        default: null,
    },
});

const step = ref(0)

const currentStep = computed(() => {
    return step.value > props.counsellorCreationStep
        ? step.value : props.counsellorCreationStep
})

// SCRUM-524: the jump-to-section menu -- one link per card on the page, in page order (a card that isn't shown has no
// link). Each card carries the matching id (`profile-section-<key>`).
const page = usePage()
const sections = computed(() => [
    { key: 'therapies', label: t('profile.page.sections.therapies') },
    { key: 'guardianship', label: t('profile.page.sections.guardianship') },
    { key: 'testimonial', label: t('profile.page.sections.testimonial') },
    { key: 'info', label: t('profile.page.sections.info') },
    { key: 'age', label: t('profile.page.sections.age') },
    { key: 'language', label: t('profile.page.sections.language'), shown: hasLocaleChoice(page.props.supportedLocales) },
    { key: 'preferences', label: t('profile.page.sections.preferences') },
    { key: 'password', label: t('profile.page.sections.password') },
    { key: 'google', label: t('profile.page.sections.google'), shown: !!props.googleSignIn },
    { key: 'two-factor', label: t('profile.page.sections.two_factor'), shown: !!page.props.features?.twoFactor },
    { key: 'notifications', label: t('profile.page.sections.notifications'), shown: !!(props.notificationRetention || props.notificationChannels) },
    { key: 'counsellor', label: t('profile.page.sections.counsellor') },
    { key: 'journal', label: t('profile.page.sections.journal') },
    { key: 'your-data', label: t('profile.page.sections.your_data') },
    { key: 'account', label: t('profile.page.sections.account') },
].filter((section) => section.shown !== false))
const sectionId = (key) => `profile-section-${key}`

function changeStep(value) {
    console.log('step value', value)
    step.value = Number(value)
}
</script>

<template>
    <Head :title="t('profile.page.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ t('profile.page.title') }}</h2>
        </template>

        <div class="py-12">
            <div class="sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 my-4 flex justify-end">
                <HelpButton
                    :title="t('profile.page.help')"
                    :page="PAGES.profile"
                />
            </div>
            
            <!-- Hero Section -->
            <div class="sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mb-8">
                <Card>
                    <div class="text-center">
                        <UpdateAvatarForm class="mb-4" />
                        <div class="text-2xl sm:text-3xl font-semibold text-gray-900 mb-1">{{ t('profile.page.welcome') }}</div>
                        <div class="text-base text-gray-600 break-all">@{{ $page.props.auth.user.username }}</div>
                    </div>
                </Card>
            </div>
            
            <!-- SCRUM-524: jump to a section -->
            <nav class="sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mb-6" :aria-label="t('profile.page.sections.label')">
                <Card>
                    <h2 class="text-sm font-semibold text-gray-900">{{ t('profile.page.sections.title') }}</h2>
                    <ul class="mt-2 flex flex-wrap gap-2">
                        <li v-for="section in sections" :key="section.key">
                            <a
                                :href="`#${sectionId(section.key)}`"
                                class="inline-flex min-h-[36px] items-center rounded-full border border-gray-200 bg-gray-50 px-3 text-sm text-gray-700 hover:bg-gray-100 hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            >{{ section.label }}</a>
                        </li>
                    </ul>
                </Card>
            </nav>

            <div class="sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <!-- SCRUM-41: first, so it isn't missed. -->
                <div
                    class="p-4 sm:p-6 bg-amber-50 border border-amber-200 shadow-sm rounded-lg"
                    v-if="mustVerifyEmail && !$page.props.auth.user?.emailVerifiedAt"
                >
                    <VerifyEmailSection
                        :status="status ?? $page.props.verificationStatus"
                        :email="$page.props.auth.user?.email"
                        class="max-w-xl"
                    />
                </div>

                
                <div id="profile-therapies-id" class="relative"></div>
                <Card :id="sectionId('therapies')" class="scroll-mt-4">
                    <TherapiesSection class="max-w-xl" />
                </Card>
                
                <div id="profile-guardianship-id" class="relative"></div>
                <Card :id="sectionId('guardianship')" class="scroll-mt-4">
                    <GuardianshipSection class="max-w-xl" />
                    <!-- SCRUM-524: a guardian's tasks, all together. -->
                    <Link v-if="$page.props.auth.user?.isGuardian" :href="route('guardian.wards')" class="mt-4 inline-block text-sm text-indigo-700 underline hover:text-indigo-900">
                        {{ t('profile.page.guardian_hub') }}
                    </Link>
                </Card>
                
                <div id="profile-testimonial-id" class="relative"></div>
                <Card :id="sectionId('testimonial')" class="scroll-mt-4">
                    <TestimonialSection
                        class="max-w-xl"
                        :addedby="$page.props.auth.user"
                        :byId="$page.props.auth.user?.id"
                        :byType="'User'"
                    />
                </Card>
                
                <div id="profile-info-id" class="relative"></div>
                <Card :id="sectionId('info')" class="scroll-mt-4">
                    <UpdateProfileInformationForm
                        class="max-w-xl"
                        :dob-change-pending-approval="dobChangePendingApproval"
                    />
                </Card>

                <Card :id="sectionId('age')" class="scroll-mt-4">
                    <AgeVerificationSection class="max-w-xl" :has-submitted-request="hasSubmittedAgeVerification" />
                </Card>

                <!-- SCRUM-485: the language the app is shown in -- only while more than one is enabled. -->
                <Card v-if="hasLocaleChoice($page.props.supportedLocales)" :id="sectionId('language')" class="scroll-mt-4">
                    <DisplayLanguageSection class="max-w-xl" />
                </Card>

                <div id="profile-pref-id" class="relative"></div>
                <Card :id="sectionId('preferences')" class="scroll-mt-4">
                    <section class="max-w-xl">
                        <h2 class="text-lg font-medium text-gray-900">{{ t('profile.page.preferences.title') }}</h2>
                        <p class="mt-1 text-sm text-gray-600">
                            {{ t('profile.page.preferences.intro') }}
                        </p>
                        <Link :href="route('preferences')" class="mt-4 inline-block text-sm text-indigo-700 underline hover:text-indigo-900">
                            {{ t('profile.page.preferences.manage') }}
                        </Link>
                    </section>
                </Card>

                <div id="profile-password-id" class="relative"></div>
                <Card :id="sectionId('password')" class="scroll-mt-4">
                    <UpdatePasswordForm class="max-w-xl" />
                </Card>

                <!-- SCRUM-455: while Google sign-in is on, or the account is connected (it can always be disconnected). -->
                <div id="profile-google-id" class="relative"></div>
                <Card v-if="googleSignIn" :id="sectionId('google')" class="scroll-mt-4">
                    <GoogleSignInSection :google="googleSignIn" class="max-w-xl" />
                </Card>

                <!-- SCRUM-34: only while the deployment has two-factor sign-in switched on. -->
                <div id="profile-two-factor-id" class="relative"></div>
                <Card v-if="$page.props.features?.twoFactor" :id="sectionId('two-factor')" class="scroll-mt-4">
                    <TwoFactorSection class="max-w-xl" />
                </Card>

                <div id="profile-notifications-id" class="relative"></div>
                <div v-if="notificationRetention || notificationChannels" :id="sectionId('notifications')" class="scroll-mt-4 space-y-6">
                    <Card v-if="notificationRetention">
                        <NotificationRetentionForm :retention="notificationRetention" class="max-w-xl" />
                    </Card>
                    <Card v-if="notificationChannels">
                        <NotificationChannelsForm :categories="notificationChannels" class="max-w-xl" />
                    </Card>
                </div>

                <div id="profile-counsellor-id" class="relative"></div>
                <Card :id="sectionId('counsellor')" class="scroll-mt-4">
                    <BecomeCounsellorForm
                        :counsellor-creation-step="currentStep"
                        @change-step="changeStep"
                        class="max-w-xl"
                    />
                </Card>

                <!-- SCRUM-36 -->
                <Card :id="sectionId('journal')" class="scroll-mt-4">
                    <section class="max-w-xl">
                        <h2 class="text-lg font-medium text-gray-900">{{ t('profile.page.journal.title') }}</h2>
                        <p class="mt-1 text-sm text-gray-600">
                            {{ t('profile.page.journal.intro') }}
                        </p>
                        <Link :href="route('profile.journal')" class="mt-4 inline-block text-sm text-indigo-700 underline hover:text-indigo-900">
                            {{ t('profile.page.journal.open') }}
                        </Link>
                    </section>
                </Card>

                <!-- SCRUM-50 -->
                <Card :id="sectionId('your-data')" class="scroll-mt-4">
                    <section class="max-w-xl">
                        <h2 class="text-lg font-medium text-gray-900">{{ t('profile.page.your_data.title') }}</h2>
                        <p class="mt-1 text-sm text-gray-600">
                            {{ t('profile.page.your_data.intro') }}
                        </p>
                        <Link :href="route('profile.your-data')" class="mt-4 inline-block text-sm text-indigo-700 underline hover:text-indigo-900">
                            {{ t('profile.page.your_data.link') }}
                        </Link>
                    </section>
                </Card>

                <div id="profile-account-id" class="relative"></div>
                <Card :id="sectionId('account')" class="scroll-mt-4">
                    <DeleteUserForm class="max-w-xl" />
                </Card>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
