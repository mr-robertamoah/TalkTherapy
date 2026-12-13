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
import { Head, Link } from '@inertiajs/vue3';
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
                <Card>
                    <TherapiesSection class="max-w-xl" />
                </Card>
                
                <div id="profile-guardianship-id" class="relative"></div>
                <Card>
                    <GuardianshipSection class="max-w-xl" />
                </Card>
                
                <div id="profile-testimonial-id" class="relative"></div>
                <Card>
                    <TestimonialSection
                        class="max-w-xl"
                        :addedby="$page.props.auth.user"
                        :byId="$page.props.auth.user?.id"
                        :byType="'User'"
                    />
                </Card>
                
                <div id="profile-info-id" class="relative"></div>
                <Card>
                    <UpdateProfileInformationForm
                        class="max-w-xl"
                        :dob-change-pending-approval="dobChangePendingApproval"
                    />
                </Card>

                <Card>
                    <AgeVerificationSection class="max-w-xl" :has-submitted-request="hasSubmittedAgeVerification" />
                </Card>

                <!-- SCRUM-485: the language the app is shown in -- only while more than one is enabled. -->
                <Card v-if="hasLocaleChoice($page.props.supportedLocales)">
                    <DisplayLanguageSection class="max-w-xl" />
                </Card>

                <div id="profile-pref-id" class="relative"></div>
                <Card>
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
                <Card>
                    <UpdatePasswordForm class="max-w-xl" />
                </Card>

                <!-- SCRUM-455: while Google sign-in is on, or the account is connected (it can always be disconnected). -->
                <div id="profile-google-id" class="relative"></div>
                <Card v-if="googleSignIn">
                    <GoogleSignInSection :google="googleSignIn" class="max-w-xl" />
                </Card>

                <!-- SCRUM-34: only while the deployment has two-factor sign-in switched on. -->
                <div id="profile-two-factor-id" class="relative"></div>
                <Card v-if="$page.props.features?.twoFactor">
                    <TwoFactorSection class="max-w-xl" />
                </Card>

                <div id="profile-notifications-id" class="relative"></div>
                <Card v-if="notificationRetention">
                    <NotificationRetentionForm :retention="notificationRetention" class="max-w-xl" />
                </Card>
                <Card v-if="notificationChannels">
                    <NotificationChannelsForm :categories="notificationChannels" class="max-w-xl" />
                </Card>

                <div id="profile-counsellor-id" class="relative"></div>
                <Card>
                    <BecomeCounsellorForm
                        :counsellor-creation-step="currentStep"
                        @change-step="changeStep"
                        class="max-w-xl"
                    />
                </Card>

                <!-- SCRUM-36 -->
                <Card>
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
                <Card>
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
                <Card>
                    <DeleteUserForm class="max-w-xl" />
                </Card>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
