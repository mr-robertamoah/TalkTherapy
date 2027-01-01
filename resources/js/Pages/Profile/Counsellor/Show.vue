<script setup>
// The counsellor's public profile -- the same for every visitor. Its counsellor sees it too, with an "Edit" link to
// their settings page (SCRUM-522, UI-13: Settings.vue -- profile and pricing, verification, payouts, account).
import Avatar from '@/Components/Avatar.vue';
import CounsellorCreationSteps from '@/Components/CounsellorCreationSteps.vue';
import useAlert from '@/Composables/useAlert';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import Alert from '@/Components/Alert.vue';
import RecognitionBadge from '@/Components/RecognitionBadge.vue';
import OwnRecognitionsCard from '@/Components/OwnRecognitionsCard.vue';
import StyledLink from '@/Components/StyledLink.vue';
import CreateTherapyButton from '@/Components/CreateTherapyButton.vue';
import TestimonialSection from '@/Components/TestimonialSection.vue';
import CounsellorVerificationBadge from '@/Components/CounsellorVerificationBadge.vue';
import CopyLinkField from '@/Components/CopyLinkField.vue';
import Card from '@/Components/Card.vue';
import CounsellorPreferencesCard from './Partials/CounsellorPreferencesCard.vue';
import CounsellorActivitiesCard from './Partials/CounsellorActivitiesCard.vue';
import { t } from '@/Support/i18n';
import useFormat from '@/Composables/useFormat';

// SCRUM-591: listed rates are whole currency units (major), shown like every other amount.
const { formatMoneyMajor } = useFormat();

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

const props = defineProps({
    counsellor: {},
    counsellorUnavailable: { type: Boolean, default: false },
    // SCRUM-51: verified and not suspended -- the profile is offered for sharing.
    shareable: { type: Boolean, default: false },
    counsellorCreationStep: {
        type: Number,
    },
    // SCRUM-476: "Counsellor of the month" months this viewer may see (GetVisibleRecognitionsAction).
    recognitionBadges: {
        type: Array,
        default: () => []
    },
    // SCRUM-476: the counsellor's own recognitions with their consent -- sent to the counsellor only.
    recognitions: {
        type: Array,
        default: () => []
    },
    // SCRUM-547 (P8-7): the organisation's display name while a revenue-share agreement is active (and the profile is
    // verified and not suspended), else null.
    practisesWithOrganization: { type: String, default: null },
    errors: null
})

const accountStatuses = computed(() => [
    {name: t('counsellors.profile.status.registered'),},
    {name: t('counsellors.profile.status.verified'),},
    {name: t('counsellors.profile.status.pending_certification'),},
    {name: t('counsellors.profile.status.certified'),},
])

// A refusal sent back here (e.g. a contact-email verification link that failed), every message it has.
watch(
    () => props.errors,
    (errors) => {
        const message = Object.values(errors ?? {}).filter(Boolean).join('\n')
        if (message) setFailedAlertData({ message })
    },
    { immediate: true }
)

const isCounsellor = computed(() => {
    return props.counsellor.userId == usePage().props.auth.user?.id
})

// SCRUM-51: this profile's own address, the same for whoever copies it.
const profileUrl = computed(() => `${window.location.origin}${route('counsellor.show', { counsellorId: props.counsellor.id }, false)}`)

// SCRUM-33 (TT-4.4c): an urgent help chat's invitation links here (?start=therapy) and opens the form.
const startTherapy = new URLSearchParams(window.location.search).get('start') === 'therapy'
const hasContact = computed(() => {
    const contactAvailable = !!(props.counsellor.phone || props.counsellor.email)

    return (isCounsellor.value || props.counsellor.contactVisible) && contactAvailable
})
// SCRUM-155 (TT-7.2c): a single pricing row with no therapyType is the flat-rate mode
// (mirrors CounsellorPricing::isFlat() server-side) -- an override row always fully specifies it.
const isFlatPricing = computed(() => {
    return props.counsellor.pricings?.length === 1 && !props.counsellor.pricings[0].therapyType
})
function formatPricingScope(pricing) {
    const per = pricing.per === 'PER_THERAPY' ? t('counsellors.profile.pricing.per_therapy') : t('counsellors.profile.pricing.per_session')
    const sessionType = pricing.sessionType === 'IN_PERSON' ? t('counsellors.profile.pricing.in_person') : t('counsellors.profile.pricing.online')

    return t('counsellors.profile.pricing.scope', { therapy_type: pricing.therapyType?.toLowerCase(), session_type: sessionType, per })
}

const editLinkClass = 'inline-flex min-h-[44px] items-center rounded-md border border-transparent bg-gray-800 px-4 text-sm font-semibold text-white shadow-sm hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2'
</script>

<template>
    <Head :title="t('counsellors.profile.title')" />

    <AuthenticatedLayout>
        <div class="pt-4 pb-12">
            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 relative">
                <div v-if="isCounsellor" class="absolute z-[1] top-0 right-2 sm:right-8 flex justify-end items-center p-2">
                    <!-- SCRUM-522: editing lives on the settings page. -->
                    <Link :href="route('counsellor.settings', { counsellorId: counsellor.id })" :class="editLinkClass">{{ t('counsellors.settings.edit_profile') }}</Link>
                </div>
                <div class="bg-white overflow-hidden rounded-b-lg border border-gray-200 shadow-sm relative pb-20">
                    <div class="relative w-full h-[200px] sm:h-[250px] md:h-[300px]">
                        <img 
                            :src="counsellor?.cover ?? ''" 
                            :alt="t('counsellors.profile.cover_alt')"
                            v-if="counsellor?.cover"
                            class="w-full h-full object-cover"
                        >
                        <div v-else class="text-sm w-full h-full flex justify-center items-center text-gray-500 bg-gradient-to-br from-blue-50 to-indigo-100">{{ t('counsellors.card.no_cover') }}</div>
                        
                        <!-- Gradient overlay -->
                        <div class="absolute inset-0 bg-gradient-to-t from-black/30 via-transparent to-transparent"></div>
                        
                        <!-- Avatar positioned at bottom of cover -->
                        <div class="absolute -bottom-16 left-4 z-20">
                            <Avatar :src="counsellor?.avatar ?? ''" :size="120" class="ring-4 ring-white shadow-lg" :alt="t('counsellors.profile.avatar_alt')"/>
                        </div>
                    </div>
                </div>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-24 sm:mt-28 relative">
                <Card :padded="false">
                    <div class="p-4 sm:p-6 text-center">
                        <div class="text-2xl sm:text-3xl md:text-4xl font-bold text-gray-900 mb-2">{{ counsellor.name }}</div>
                        <!-- SCRUM-30: visible to everyone, signed out too. -->
                        <div class="mb-3 flex justify-center">
                            <CounsellorVerificationBadge :verification="counsellor.verification" size="md" />
                        </div>
                        <!-- SCRUM-476: the month only, never stars. -->
                        <div v-if="recognitionBadges.length" class="mb-3 flex flex-wrap justify-center gap-2">
                            <RecognitionBadge v-for="month in recognitionBadges" :key="month" :month="month" />
                        </div>
                        <div class="w-16 h-1 bg-blue-600 mx-auto mb-4"></div>
                        <div
                            v-if="counsellor.profession"
                            class="text-gray-600 capitalize text-lg font-medium"
                        >{{ counsellor.profession.name }}</div>
                        <div v-else class="text-gray-500 text-sm">{{ t('counsellors.profile.no_profession') }}</div>
                        <!-- SCRUM-547 (P8-7): the organisation's name only, never the terms. -->
                        <div v-if="practisesWithOrganization" class="mt-2 text-sm text-gray-600">{{ t('counsellors.profile.practises_with', { organisation: practisesWithOrganization }) }}</div>
                    </div>
                </Card>
            </div>

            <!-- SCRUM-476: the counsellor's own recognitions and featuring consent. -->
            <div v-if="isCounsellor && recognitions.length" class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8 relative">
                <OwnRecognitionsCard
                    :recognitions="recognitions"
                    @done="(message) => setSuccessAlertData({ message })"
                    @failed="(message) => setFailedAlertData({ message })"
                />
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8 relative">
                <Card>
                    <div class="text-lg font-medium text-gray-900 mb-4">{{ t('counsellors.profile.about.title') }}</div>
                    <div class="text-sm text-gray-600 mb-6">
                        {{ isCounsellor ? t('counsellors.profile.about.intro_own') : t('counsellors.profile.about.intro') }}
                    </div>

                    <div v-if="counsellor.about" class="bg-gray-50 rounded-lg p-6 border-l-4 border-blue-600">
                        <p class="text-gray-800 leading-relaxed text-center italic">{{ counsellor.about }}</p>
                    </div>
                    <div v-else class="text-center py-8 text-gray-500">
                        <div class="text-4xl mb-2">📝</div>
                        <div>{{ t('counsellors.profile.about.empty') }}</div>
                    </div>
                </Card>
            </div>
                
            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8 relative">
                <Card class="relative">
                    <div class="text-lg font-medium text-gray-900 mb-4">{{ t('counsellors.profile.pricing.title') }}</div>
                    <div class="text-sm text-gray-600 mb-6">
                        {{
                            isCounsellor
                                ? t('counsellors.profile.pricing.intro_own')
                                : t('counsellors.profile.pricing.intro')
                        }}
                    </div>

                    <div v-if="counsellor.pricings?.length" class="space-y-3">
                        <div v-if="isFlatPricing" class="bg-gray-50 rounded-lg p-6 text-center">
                            <div class="text-xs text-gray-500 uppercase tracking-wide mb-1">{{ t('counsellors.profile.pricing.starting_from') }}</div>
                            <div class="text-2xl font-bold text-gray-900">{{ formatMoneyMajor(counsellor.pricings[0].amount, counsellor.pricings[0].currency) }}</div>
                        </div>
                        <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div v-for="pricing in counsellor.pricings" :key="pricing.id" class="bg-gray-50 rounded-lg p-4">
                                <div class="text-xs text-gray-500 capitalize">{{ formatPricingScope(pricing) }}</div>
                                <div class="text-lg font-bold text-gray-900">{{ formatMoneyMajor(pricing.amount, pricing.currency) }}</div>
                            </div>
                        </div>
                    </div>
                    <div v-else class="text-center py-8 text-gray-500">
                        <div class="text-4xl mb-2">💰</div>
                        <div>{{ isCounsellor ? t('counsellors.profile.pricing.empty_own') : t('counsellors.profile.pricing.empty') }}</div>
                    </div>
                </Card>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8 relative">
                <Card>
                    <TestimonialSection
                        class="max-w-xl"
                        :addedby="counsellor"
                        :byId="counsellor?.id"
                        :byType="'Counsellor'"
                    />
                </Card>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8 relative">
                <Card class="relative">
                    <div class="text-lg font-medium text-gray-900 mb-4">{{ t('counsellors.profile.contact.title') }}</div>
                    
                    <div v-if="hasContact" class="space-y-6">
                        <div v-if="counsellor.phone" class="flex items-center space-x-4 p-4 bg-gray-50 rounded-lg">
                            <div class="w-10 h-10 bg-blue-600 rounded-full flex items-center justify-center">
                                <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"></path>
                                </svg>
                            </div>
                            <div>
                                <div class="text-sm text-gray-500 font-medium">{{ t('counsellors.profile.contact.phone') }}</div>
                                <div class="text-gray-900 font-semibold">{{ counsellor.phone }}</div>
                            </div>
                        </div>
                        
                        <div v-if="counsellor.email" class="flex items-center space-x-4 p-4 bg-gray-50 rounded-lg">
                            <div class="w-10 h-10 shrink-0 bg-blue-600 rounded-full flex items-center justify-center">
                                <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 4.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                                </svg>
                            </div>
                            <div class="min-w-0">
                                <div class="text-sm text-gray-500 font-medium">{{ t('counsellors.profile.contact.email') }}</div>
                                <div class="text-gray-900 font-semibold break-all">{{ counsellor.email }}</div>
                            </div>
                        </div>
                    </div>
                    
                    <div v-else class="text-center py-8 text-gray-500">
                        <div class="text-4xl mb-2">📞</div>
                        <div>{{ t('counsellors.profile.contact.empty') }}</div>
                    </div>

                </Card>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8 relative">
                <CounsellorPreferencesCard :counsellor="counsellor" :own="isCounsellor" />
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8">
                <Card>
                    <div class="capitalize text-lg font-medium text-gray-900">{{ t('counsellors.profile.account_status.title') }}</div>
                    <div class="mt-1 text-sm text-gray-600">{{ t('counsellors.profile.account_status.intro') }}</div>

                    <div class="mt-4 mb-2">
                        <CounsellorCreationSteps
                            :current-step="counsellorCreationStep"
                            :steps="accountStatuses"
                        />
                    </div>
                </Card>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8">
                <CounsellorActivitiesCard :counsellor="counsellor" :own="isCounsellor" />
            </div>

            <!-- SCRUM-51: share the profile -- its counsellor always sees this (and why not, until they can);
                 visitors only while it's shareable. -->
            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8" v-if="isCounsellor || shareable">
                <Card as="section" class="text-gray-900" aria-labelledby="share-profile-title">
                    <h3 id="share-profile-title" class="text-lg font-medium text-gray-900">{{ isCounsellor ? t('counsellors.profile.share.title_own') : t('counsellors.profile.share.title') }}</h3>
                    <template v-if="shareable">
                        <p class="mt-1 mb-4 text-sm text-gray-600">
                            {{ isCounsellor ? t('counsellors.profile.share.intro_own') : t('counsellors.profile.share.intro') }}
                        </p>
                        <CopyLinkField
                            id="profile-share-url"
                            :url="profileUrl"
                            :label="t('counsellors.profile.share.link_label')"
                            :share="{ title: counsellor.name, text: t('counsellors.profile.share.text', { name: counsellor.name }) }"
                        />
                    </template>
                    <p v-else class="mt-1 text-sm text-gray-600">
                        {{ counsellorUnavailable ? t('counsellors.profile.share.suspended') : t('counsellors.profile.share.unverified') }}
                    </p>
                </Card>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-8" v-if="!isCounsellor">
                <Card class="text-gray-900">
                    <div class="capitalize text-lg font-medium text-gray-900">{{ t('counsellors.profile.therapy.title') }}</div>
                    <div v-if="counsellorUnavailable" class="mt-1 text-sm text-gray-600">
                        {{ t('counsellors.profile.therapy.unavailable') }}
                    </div>
                    <div v-else class="mt-1 text-sm text-gray-600">
                        {{ t('counsellors.profile.therapy.intro') }}
                    </div>
                    <div v-if="!$page.props.auth.user && !counsellorUnavailable" class="mt-1 text-sm text-red-600">
                        {{ t('counsellors.profile.therapy.login_needed') }}
                    </div>

                    <div v-if="!counsellorUnavailable" class="flex justify-end mt-6 ">

                        <CreateTherapyButton :counsellor="counsellor" :open-individual-form="startTherapy && !isCounsellor" v-if="$page.props.auth.user"/>
                        <StyledLink v-else :text="t('counsellors.profile.therapy.login_link')" :href="route('login')"/>
                    </div>
                </Card>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto px-4 sm:px-6 lg:px-8 mt-12">
                <Card class="text-gray-900 text-center text-sm">
                    {{
                        isCounsellor
                            ? t('counsellors.profile.farewell_own')
                            : t('counsellors.profile.farewell', { name: counsellor.name })
                    }}
                </Card>
            </div>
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
