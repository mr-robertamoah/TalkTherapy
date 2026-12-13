<script setup>
import Avatar from '@/Components/Avatar.vue';
import CounsellorCreationSteps from '@/Components/CounsellorCreationSteps.vue';
import FormLoader from '@/Components/FormLoader.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ProfileInformationDisplay from '@/Components/ProfileInformationDisplay.vue';
import TextBox from '@/Components/TextBox.vue';
import TextInput from '@/Components/TextInput.vue';
import useAlert from '@/Composables/useAlert';
import useModal from '@/Composables/useModal';
import useFormat from '@/Composables/useFormat';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { onMounted, ref, watchEffect } from 'vue';
import { computed } from 'vue';
import { watch } from 'vue';
import Alert from '@/Components/Alert.vue';
import Checkbox from '@/Components/Checkbox.vue';
import ActivityBadge from '@/Components/ActivityBadge.vue';
import ProfileEditButton from '@/Components/ProfileEditButton.vue';
import UpdateCounsellorContact from '@/Components/UpdateCounsellorContact.vue';
import UpdateCounsellorInformation from '@/Components/UpdateCounsellorInformation.vue';
import UpdateCounsellorPreferences from '@/Components/UpdateCounsellorPreferences.vue';
import UpdateCounsellorPricing from '@/Components/UpdateCounsellorPricing.vue';
import UpdateCounsellorPayoutDestination from '@/Components/UpdateCounsellorPayoutDestination.vue';
import Item from '@/Components/Item.vue';
import UpdateCounsellorImages from '@/Components/UpdateCounsellorImages.vue';
import DangerButton from '@/Components/DangerButton.vue';
import WarningButton from '@/Components/WarningButton.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import RequirementStatus from '@/Components/RequirementStatus.vue';
import LicenseAuthoritySection from './LicenseAuthoritySection.vue';
import RecognitionBadge from '@/Components/RecognitionBadge.vue';
import OwnRecognitionsCard from '@/Components/OwnRecognitionsCard.vue';
import StyledLink from '@/Components/StyledLink.vue';
import CreateTherapyButton from '@/Components/CreateTherapyButton.vue';
import TestimonialSection from '@/Components/TestimonialSection.vue';
import CounsellorVerificationBadge from '@/Components/CounsellorVerificationBadge.vue';
import CounsellorVerificationStatusCard from '@/Components/CounsellorVerificationStatusCard.vue';
import CopyLinkField from '@/Components/CopyLinkField.vue';
import CommissionFreeNotice from '@/Components/CommissionFreeNotice.vue';
import FeeWaivedBadge from '@/Components/FeeWaivedBadge.vue';
import { t } from '@/Support/i18n';

const { modalData, showModal } = useModal()
const { alertData, clearAlertData, setAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

const props = defineProps({
    counsellor: {},
    counsellorUnavailable: { type: Boolean, default: false },
    // SCRUM-51: verified and not suspended -- the profile is offered for sharing.
    shareable: { type: Boolean, default: false },
    counsellorCreationStep: {
        type: Number,
    },
    loadedCases: {
        default: []
    },
    loadedLanguages: {
        default: []
    },
    loadedReligions: {
        default: []
    },
    loadedProfessions: {
        default: []
    },
    payoutOverview: {
        default: null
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
    errors: null
})

const verifyForm = useForm({
    nationalIdFile: null,
    nationalIdNumber: '',
    licenseFile: null,
    licenseNumber: '',
    licensingAuthorityId: null,
})
const deleteForm = useForm({
    password: '',
})
const deletePasswordInput = ref(null)
const emailVerificationForm = useForm({})

const nationalIdFile = ref(null)
// SCRUM-301: the selected licensing authority's licence type (FILE, NUMBER or BOTH).
const licenseType = ref(null)
const formDataChanged = ref(false)
const loading = ref(false)
const accountStatuses = computed(() => [
    {name: t('counsellors.profile.status.registered'),},
    {name: t('counsellors.profile.status.verified'),},
    {name: t('counsellors.profile.status.pending_certification'),},
    {name: t('counsellors.profile.status.certified'),},
])

watch(
    () => props.errors,
    () => {
        alertCounsellor()
    }
)
watchEffect(
    () => {
        if (props.errors.message)
            setFailedAlertData({
                message: props.errors.message,
            })
    }
)

const isCounsellor = computed(() => {
    return props.counsellor.userId == usePage().props.auth.user?.id
})

// SCRUM-51: this profile's own address, the same for whoever copies it.
const profileUrl = computed(() => `${window.location.origin}${route('counsellor.show', { counsellorId: props.counsellor.id }, false)}`)

// SCRUM-31: a reminder's link (?verify=1) opens the verify form, when they may ask now.
onMounted(() => {
    if (isCounsellor.value && new URLSearchParams(window.location.search).has('verify')
        && props.counsellor.verification?.mayRequest && !props.counsellor.verification?.hasPendingRequest)
        showModal('verify')
})
// SCRUM-33 (TT-4.4c): an urgent help chat's invitation links here (?start=therapy) and opens the form.
const startTherapy = new URLSearchParams(window.location.search).get('start') === 'therapy'
const hasContact = computed(() => {
    const contactAvailable = !!(props.counsellor.phone || props.counsellor.email)

    if (
        (props.counsellor.userId == usePage().props.auth.user?.id || props.counsellor.contactVisible) &&
        contactAvailable
    ) return true

    return false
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

// TT-7.6d/SCRUM-228: payoutOverview's money fields are minor units (pesewas/cents), unlike
// pricing/paymentData amounts which are already major units at the source (see
// CounsellorEarningResource's own comment for why these two conventions genuinely differ here).
const { formatDate, formatMoney: formatAmount } = useFormat()
function formatMoney(minorUnitsAmount, currency) {
    if (minorUnitsAmount == null || !currency) return '--'

    return formatAmount(minorUnitsAmount, currency)
}

const hasPayoutDestination = computed(() => !!props.payoutOverview?.payoutAccount)
const latestPayout = computed(() => props.payoutOverview?.payoutHistory?.[0] ?? null)
// Reuses usePayment's isRetryStatus amber-styling *convention* (TT-7.4-retry/SCRUM-222), not
// its implementation -- CounsellorPayoutStatusEnum has no ABANDONED-equivalent state, so a bare
// FAILED check is this domain's correct equivalent, not an accidental duplication of that helper.
const isRetryablePayout = computed(() => latestPayout.value?.status === 'FAILED')
const belowMinimumPayout = computed(() => {
    const { availableAmount, minimumPayoutAmount } = props.payoutOverview ?? {}

    return minimumPayoutAmount != null && (availableAmount ?? 0) < minimumPayoutAmount
})
const canTriggerPayout = computed(() => {
    return !props.payoutOverview?.onHold
        && hasPayoutDestination.value
        && (props.payoutOverview?.availableAmount ?? 0) > 0
        && !belowMinimumPayout.value
        && !['PENDING', 'PROCESSING'].includes(latestPayout.value?.status)
})
const payoutDisabledReason = computed(() => {
    // SCRUM-363
    if (props.payoutOverview?.onHold) {
        return props.payoutOverview.onHoldUntil
            ? t('counsellors.profile.payouts.on_hold_until', { date: formatDate(props.payoutOverview.onHoldUntil) })
            : t('counsellors.profile.payouts.on_hold')
    }
    if (!hasPayoutDestination.value) return t('counsellors.profile.payouts.no_destination_reason')
    if (['PENDING', 'PROCESSING'].includes(latestPayout.value?.status)) return t('counsellors.profile.payouts.in_progress')
    if (belowMinimumPayout.value) {
        return t('counsellors.profile.payouts.below_minimum', { amount: formatMoney(props.payoutOverview.minimumPayoutAmount, props.payoutOverview.currency) })
    }
    if (!(props.payoutOverview?.availableAmount ?? 0) > 0) return t('counsellors.profile.payouts.nothing_available')

    return ''
})

// A payout's status, worded; anything unknown as the server sends it, lower-cased (as before).
function payoutStatusLabel(status) {
    return {
        PENDING: () => t('counsellors.profile.payouts.status.pending'),
        PROCESSING: () => t('counsellors.profile.payouts.status.processing'),
        SUCCEEDED: () => t('counsellors.profile.payouts.status.succeeded'),
        FAILED: () => t('counsellors.profile.payouts.status.failed'),
    }[status]?.() ?? status.toLowerCase()
}

const payoutForm = useForm({})
const triggeringPayout = ref(false)
// SCRUM-513: a payout is confirmed first, showing the amount and where it goes.
const confirmingPayout = ref(false)

const payoutDestinationLabel = computed(() => {
    const account = props.payoutOverview?.payoutAccount
    if (!account) return ''

    const type = account.type === 'MOBILE_MONEY' ? t('counsellors.profile.payouts.mobile_money') : t('counsellors.profile.payouts.bank_account')

    return [type, account.maskedAccountNumber, account.bankName].filter(Boolean).join(' · ') + ` (${account.currency})`
})
const payoutAmountLabel = computed(() => formatMoney(props.payoutOverview?.availableAmount, props.payoutOverview?.currency))

function triggerPayout() {
    triggeringPayout.value = true

    payoutForm.post(route('payout.trigger'), {
        onSuccess: () => {
            confirmingPayout.value = false
            setSuccessAlertData({ message: t('counsellors.profile.payouts.requested') })
        },
        onError: (errors) => {
            confirmingPayout.value = false
            if (errors.alert) {
                setAlertData({ show: true, type: 'failed', message: errors.alert })
            }
        },
        onFinish: () => {
            triggeringPayout.value = false
        },
    })
}

const computedClasses = computed(() => {
    return [
        'bg-gray-300 text-gray-700',
        'bg-blue-300 text-blue-700',
        'bg-yellow-300 text-yellow-700',
        'bg-green-300 text-green-700',
    ][props.counsellorCreationStep - 1]
})

function alertCounsellor() {
    const errors = usePage().props.errors
    const keys = Object.keys(errors ?? {})
    let message = ''

    keys.forEach((key) => {
        if (!errors[key]) return
        if (message) message += '\n'

        message += errors[key]
    })

    if (!message) return

    setAlertData({
        show: true,
        message,
        type: 'failed',
    })
}

function deleteCounsellor() {

    deleteForm.delete(route(`counsellor.delete`, { counsellorId: props.counsellor?.id}), {
        preserveScroll: true,
        onSuccess: () => {
            closeModal()
        },
        onError: () => {
            deletePasswordInput.value?.focus()
        },
        onBefore: () => {
            loading.value = true
        },
        onFinish: () => {
            loading.value = false
            deleteForm.reset()
        },
    })
}

function changeFile(e) {
    if (e.target.files?.length) {
        verifyForm.nationalIdFile = e.target.files[0]
        nationalIdFile.value.value = ''
    }
    
}

function verifyCounsellor() {
    
    if (
        !(usePage().props.auth.user?.gender)
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.profile.verify.needs_gender'),
            type: 'failed',
        })
        return
    }
    
    if (
        !(props.counsellor?.email) && 
        !(props.counsellor?.phone)
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.profile.verify.needs_contact'),
            type: 'failed',
        })
        return
    }
    
    if (
        !(props.counsellor?.emailVerified)
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.profile.verify.needs_email_verified'),
            type: 'failed',
        })
        return
    }
    
    if (
        !(verifyForm.nationalIdFile) &&
        !(verifyForm.nationalIdNumber)
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.profile.verify.needs_national_id'),
            type: 'failed',
        })
        return
    }
    
    if (
        !(verifyForm.licensingAuthorityId)
    ) {
        setAlertData({
            show: true,
            message: t('counsellors.profile.verify.needs_authority'),
            type: 'failed',
        })
        return
    }
    
    // SCRUM-301: exactly what the selected authority's licence consists of -- a copy of the document
    // (FILE), its number (NUMBER), or both (BOTH). The server checks the same.
    const needsFile = ['FILE', 'BOTH'].includes(licenseType.value)
    const needsNumber = ['NUMBER', 'BOTH'].includes(licenseType.value)
    if (
        (needsFile && !verifyForm.licenseFile) ||
        (needsNumber && !verifyForm.licenseNumber)
    ) {
        setAlertData({
            show: true,
            message: needsFile && needsNumber
                ? t('counsellors.profile.verify.needs_licence_both')
                : needsFile
                    ? t('counsellors.profile.verify.needs_licence_file')
                    : t('counsellors.profile.verify.needs_licence_number'),
            type: 'failed',
        })
        return
    }

    verifyForm.post(route(`counsellor.verify`, { counsellorId: props.counsellor?.id}), {
        onSuccess: () => {
            closeModal()
            setAlertData({
                show: true,
                message: t('counsellors.profile.verify.sent'),
                type: 'success',
            })
        },
        onBefore: () => {
            loading.value = true
        },
        onFinish: () => {
            loading.value = false
        },
    })
}

function requestEmailVerification() {
    emailVerificationForm.post(route(`counsellor.email.verification`, { counsellorId: props.counsellor?.id}), {
        onSuccess: () => {
            closeModal()
        },
        onBefore: () => {
            loading.value = true
        },
        onFinish: () => {
            loading.value = false
        },
    })
}
 
function closeModal() {
    modalData.value.type = ''
    modalData.value.show = false
}

</script>

<template>
    <Head :title="t('counsellors.profile.title')" />
    
    <AuthenticatedLayout>
        <div class="pt-4 pb-12">
            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 relative">
                <div v-if="isCounsellor" class="absolute z-[1] top-0 right-2 sm:right-8 flex justify-end items-center p-2">
                    <ProfileEditButton
                        v-if="isCounsellor"
                        class="mr-2"
                        @click="() => showModal('update images')"
                    />
                    <div :class="`${computedClasses} p-2 cursor-none rounded font-semibold tracking-wide capitalize`">{{ accountStatuses[counsellorCreationStep - 1].name }}</div>
                </div>
                <div class="bg-white overflow-hidden shadow-xl border border-gray-100 sm:rounded-b-xl relative pb-20">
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

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-24 sm:mt-28 relative">
                <div v-if="isCounsellor" class="absolute z-[1] top-0 right-2 sm:right-8 flex justify-end items-center p-2">
                    <ProfileEditButton
                        class="mr-2"
                        @click="() => showModal('update main')"
                    />
                </div>
                <div class="bg-white overflow-hidden shadow-xl border border-gray-100 sm:rounded-xl">
                    <div class="p-8 text-center"
                        :class="{'pt-12': isCounsellor}"
                    >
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
                    </div>
                </div>
            </div>

            <!-- SCRUM-476: the counsellor's own recognitions and featuring consent. -->
            <div v-if="isCounsellor && recognitions.length" class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8 relative">
                <OwnRecognitionsCard
                    :recognitions="recognitions"
                    @done="(message) => setSuccessAlertData({ message })"
                    @failed="(message) => setFailedAlertData({ message })"
                />
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8 relative">
                <div v-if="isCounsellor" class="absolute z-[1] top-0 right-2 sm:right-8 flex justify-end items-center p-2">
                    <ProfileEditButton
                        class="mr-2"
                        @click="() => showModal('update main')"
                    />
                </div>
                <div class="bg-white overflow-hidden shadow-xl border border-gray-100 sm:rounded-xl">
                    <div class="p-8">
                        <div class="text-xl font-bold text-gray-900 mb-2">{{ t('counsellors.profile.about.title') }}</div>
                        <div class="w-12 h-1 bg-blue-600 mb-4"></div>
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
                    </div>
                </div>
            </div>
                
            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8 relative">
                <div v-if="isCounsellor" class="absolute z-[1] top-0 right-2 sm:right-8 flex justify-end items-center p-2">
                    <ProfileEditButton
                        class="mr-2"
                        @click="() => showModal('update pricing')"
                    />
                </div>
                <div class="bg-white overflow-hidden shadow-xl border border-gray-100 sm:rounded-xl relative">
                    <div class="p-8">
                        <div class="text-xl font-bold text-gray-900 mb-2">{{ t('counsellors.profile.pricing.title') }}</div>
                        <div class="w-12 h-1 bg-blue-600 mb-4"></div>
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
                                <div class="text-2xl font-bold text-gray-900">{{ counsellor.pricings[0].currency }} {{ counsellor.pricings[0].amount }}</div>
                            </div>
                            <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div v-for="pricing in counsellor.pricings" :key="pricing.id" class="bg-gray-50 rounded-lg p-4">
                                    <div class="text-xs text-gray-500 capitalize">{{ formatPricingScope(pricing) }}</div>
                                    <div class="text-lg font-bold text-gray-900">{{ pricing.currency }} {{ pricing.amount }}</div>
                                </div>
                            </div>
                        </div>
                        <div v-else class="text-center py-8 text-gray-500">
                            <div class="text-4xl mb-2">💰</div>
                            <div>{{ isCounsellor ? t('counsellors.profile.pricing.empty_own') : t('counsellors.profile.pricing.empty') }}</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8 relative">
                <div class="p-4 sm:p-8 bg-white shadow sm:rounded-lg">
                    <TestimonialSection
                        class="max-w-xl"
                        :addedby="counsellor"
                        :byId="counsellor?.id"
                        :byType="'Counsellor'"
                    />
                </div>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8 relative">
                <div v-if="isCounsellor" class="absolute z-[1] top-0 right-2 sm:right-8 flex justify-end items-center p-2">
                    <ProfileEditButton
                        class="mr-2"
                        @click="() => showModal('update contact')"
                    />
                </div>
                <div class="bg-white overflow-hidden shadow-xl border border-gray-100 sm:rounded-xl relative">
                    <div class="p-8">
                        <div class="text-xl font-bold text-gray-900 mb-2">{{ t('counsellors.profile.contact.title') }}</div>
                        <div class="w-12 h-1 bg-blue-600 mb-6"></div>
                        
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
                                <div class="w-10 h-10 bg-blue-600 rounded-full flex items-center justify-center">
                                    <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 4.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                                    </svg>
                                </div>
                                <div>
                                    <div class="text-sm text-gray-500 font-medium">{{ t('counsellors.profile.contact.email') }}</div>
                                    <div class="text-gray-900 font-semibold">{{ counsellor.email }}</div>
                                </div>
                            </div>
                        </div>
                        
                        <div v-else class="text-center py-8 text-gray-500">
                            <div class="text-4xl mb-2">📞</div>
                            <div>{{ t('counsellors.profile.contact.empty') }}</div>
                        </div>

                        <div class="mt-6 flex justify-end" v-if="isCounsellor && !counsellor?.emailVerified">
                            <PrimaryButton @click="requestEmailVerification">{{ t('counsellors.profile.contact.request_email_verification') }}</PrimaryButton>
                        </div>
                    </div>
                </div>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8 relative">
                <div v-if="isCounsellor" class="absolute z-[1] top-0 right-2 sm:right-8 flex justify-end items-center p-2">
                    <ProfileEditButton
                        class="mr-2"
                        @click="() => showModal('update preferences')"
                    />
                </div>
                <div class="bg-white overflow-hidden shadow-xl border border-gray-100 sm:rounded-xl relative">
                    <div class="p-8">
                        <div class="text-xl font-bold text-gray-900 mb-2">{{ t('counsellors.profile.preferences.title') }}</div>
                        <div class="w-12 h-1 bg-blue-600 mb-4"></div>
                        <div class="text-sm text-gray-600 mb-8">
                            {{ 
                                isCounsellor
                                    ? t('counsellors.profile.preferences.intro_own')
                                    : t('counsellors.profile.preferences.intro')
                            }}
                        </div>
                        
                        <div class="space-y-8">
                            <div>
                                <div class="flex items-center space-x-2 mb-4">
                                    <div class="w-6 h-6 bg-green-600 rounded-full flex items-center justify-center">
                                        <svg class="w-3 h-3 text-white" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                        </svg>
                                    </div>
                                    <h3 class="font-semibold text-gray-900">{{ t('counsellors.profile.preferences.cases') }}</h3>
                                </div>
                                <div v-if="counsellor.cases?.length" class="flex flex-wrap gap-2">
                                    <Item v-for="item in counsellor.cases" :key="item.id" :item="item" class="bg-green-50 border-green-200" />
                                </div>
                                <div v-else class="text-gray-500 text-sm bg-gray-50 p-4 rounded-lg text-center">
                                    {{ isCounsellor ? t('counsellors.profile.preferences.cases_empty_own') : t('counsellors.profile.preferences.cases_empty') }}
                                </div>
                            </div>
                            
                            <div>
                                <div class="flex items-center space-x-2 mb-4">
                                    <div class="w-6 h-6 bg-blue-600 rounded-full flex items-center justify-center">
                                        <svg class="w-3 h-3 text-white" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M7 2a1 1 0 011 1v1h3a1 1 0 110 2H9.578a18.87 18.87 0 01-1.724 4.78c.29.354.596.696.914 1.026a1 1 0 11-1.44 1.389c-.188-.196-.373-.396-.554-.6a19.098 19.098 0 01-3.107 3.567 1 1 0 01-1.334-1.49 17.087 17.087 0 003.13-3.733 18.992 18.992 0 01-1.487-2.494 1 1 0 111.79-.89c.234.47.489.928.764 1.372.417-.934.752-1.913.997-2.927H3a1 1 0 110-2h3V3a1 1 0 011-1zm6 6a1 1 0 01.894.553l2.991 5.982a.869.869 0 01.02.037l.99 1.98a1 1 0 11-1.79.895L15.383 16h-4.764l-.723 1.447a1 1 0 11-1.79-.894l.99-1.98.019-.038 2.99-5.982A1 1 0 0113 8zm-1.382 6h2.764L13 12.236 11.618 14z"></path>
                                        </svg>
                                    </div>
                                    <!-- The languages this counsellor speaks: their names are the counsellor's own data, never translated. -->
                                    <h3 class="font-semibold text-gray-900">{{ t('counsellors.profile.preferences.languages_spoken') }}</h3>
                                </div>
                                <div v-if="counsellor.languages?.length" class="flex flex-wrap gap-2">
                                    <Item v-for="item in counsellor.languages" :key="item.id" :item="item" class="bg-blue-50 border-blue-200" />
                                </div>
                                <div v-else class="text-gray-500 text-sm bg-gray-50 p-4 rounded-lg text-center">
                                    {{ isCounsellor ? t('counsellors.profile.preferences.languages_spoken_empty_own') : t('counsellors.profile.preferences.languages_spoken_empty') }}
                                </div>
                            </div>
                            
                            <div>
                                <div class="flex items-center space-x-2 mb-4">
                                    <div class="w-6 h-6 bg-purple-600 rounded-full flex items-center justify-center">
                                        <svg class="w-3 h-3 text-white" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"></path>
                                        </svg>
                                    </div>
                                    <h3 class="font-semibold text-gray-900">{{ t('counsellors.profile.preferences.religions') }}</h3>
                                </div>
                                <div v-if="counsellor.religions?.length" class="flex flex-wrap gap-2">
                                    <Item v-for="item in counsellor.religions" :key="item.id" :item="item" class="bg-purple-50 border-purple-200" />
                                </div>
                                <div v-else class="text-gray-500 text-sm bg-gray-50 p-4 rounded-lg text-center">
                                    {{ isCounsellor ? t('counsellors.profile.preferences.religions_empty_own') : t('counsellors.profile.preferences.religions_empty') }}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <div class="capitalize text-lg font-medium text-gray-900">{{ t('counsellors.profile.account_status.title') }}</div>
                        <div
                            class="mt-1 text-sm text-gray-600"
                        >{{
                            isCounsellor 
                                ? t('counsellors.profile.account_status.intro_own')
                                : t('counsellors.profile.account_status.intro')
                        }}</div>

                        <div class="mt-4 mb-2">
                            <CounsellorCreationSteps
                                :current-step="counsellorCreationStep"
                                :steps="isCounsellor ? [] : accountStatuses"
                            />
                        </div>

                        <div class="mt-4 mb-2 flex items-end p-2 flex-col space-y-4" v-if="isCounsellor">
                            <CounsellorVerificationStatusCard
                                v-if="counsellor.verification"
                                class="w-full"
                                :verification="counsellor.verification"
                                @verify="() => showModal('verify')"
                            />
                            <div v-if="counsellorCreationStep == 2" class=" text-sm text-gray-600 w-full text-start">{{ t('counsellors.profile.account_status.verified_start') }} <Link :href="route('home')" class="font-bold mx-1 cursor-pointer p-1 rounded bg-gray-200">{{ t('counsellors.profile.account_status.verified_link') }}</Link> {{ t('counsellors.profile.account_status.verified_end') }}</div>
                            <div v-if="counsellorCreationStep >= 3" class=" text-sm text-gray-600 w-full text-start">{{ t('counsellors.profile.account_status.certified_start') }} <Link :href="route('therapies')" class="font-bold mx-1 cursor-pointer p-1 rounded bg-gray-200">{{ t('counsellors.profile.account_status.certified_link') }}</Link> {{ t('counsellors.profile.account_status.certified_end') }}</div>      
                        </div>
                    </div>
                </div>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8">
                <div class="bg-white overflow-hidden shadow-xl border border-gray-100 sm:rounded-xl">
                    <div class="p-8">
                        <div class="text-xl font-bold text-gray-900 mb-2">{{ t('counsellors.profile.activities.title') }}</div>
                        <div class="w-12 h-1 bg-blue-600 mb-4"></div>
                        <div class="text-sm text-gray-600 mb-8">
                            {{ 
                                isCounsellor
                                    ? t('counsellors.profile.activities.intro_own')
                                    : t('counsellors.profile.activities.intro')
                            }}
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div class="bg-blue-50 p-6 rounded-lg border border-blue-200">
                                <div class="flex items-center space-x-3">
                                    <div class="w-10 h-10 bg-blue-600 rounded-full flex items-center justify-center">
                                        <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M4 4a2 2 0 00-2 2v4a2 2 0 002 2V6h10a2 2 0 00-2-2H4zm2 6a2 2 0 012-2h8a2 2 0 012 2v4a2 2 0 01-2 2H8a2 2 0 01-2-2v-4zm6 4a2 2 0 100-4 2 2 0 000 4z"></path>
                                        </svg>
                                    </div>
                                    <div>
                                        <div class="text-2xl font-bold text-blue-900">{{ counsellor.paidTherapiesCount || 0 }}</div>
                                        <div class="text-sm text-blue-700 font-medium">{{ t('counsellors.profile.activities.paid_therapies') }}</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="bg-green-50 p-6 rounded-lg border border-green-200">
                                <div class="flex items-center space-x-3">
                                    <div class="w-10 h-10 bg-green-600 rounded-full flex items-center justify-center">
                                        <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M3 4a1 1 0 011-1h12a1 1 0 011 1v2a1 1 0 01-1 1H4a1 1 0 01-1-1V4zM3 10a1 1 0 011-1h6a1 1 0 011 1v6a1 1 0 01-1 1H4a1 1 0 01-1-1v-6zM14 9a1 1 0 00-1 1v6a1 1 0 001 1h2a1 1 0 001-1v-6a1 1 0 00-1-1h-2z"></path>
                                        </svg>
                                    </div>
                                    <div>
                                        <div class="text-2xl font-bold text-green-900">{{ counsellor.freeTherapiesCount || 0 }}</div>
                                        <div class="text-sm text-green-700 font-medium">{{ t('counsellors.profile.activities.free_therapies') }}</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="bg-purple-50 p-6 rounded-lg border border-purple-200">
                                <div class="flex items-center space-x-3">
                                    <div class="w-10 h-10 bg-purple-600 rounded-full flex items-center justify-center">
                                        <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M2 6a2 2 0 012-2h6a2 2 0 012 2v8a2 2 0 01-2 2H4a2 2 0 01-2-2V6zM14.553 7.106A1 1 0 0014 8v4a1 1 0 00.553.894l2 1A1 1 0 0018 13V7a1 1 0 00-1.447-.894l-2 1z"></path>
                                        </svg>
                                    </div>
                                    <div>
                                        <div class="text-2xl font-bold text-purple-900">{{ counsellor.onlineSessionsHeldCount || 0 }}</div>
                                        <div class="text-sm text-purple-700 font-medium">{{ t('counsellors.profile.activities.online_sessions') }}</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="bg-orange-50 p-6 rounded-lg border border-orange-200">
                                <div class="flex items-center space-x-3">
                                    <div class="w-10 h-10 bg-orange-600 rounded-full flex items-center justify-center">
                                        <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M13 6a3 3 0 11-6 0 3 3 0 016 0zM18 8a2 2 0 11-4 0 2 2 0 014 0zM14 15a4 4 0 00-8 0v3h8v-3z"></path>
                                        </svg>
                                    </div>
                                    <div>
                                        <div class="text-2xl font-bold text-orange-900">{{ counsellor.groupTherapiesCount || 0 }}</div>
                                        <div class="text-sm text-orange-700 font-medium">{{ t('counsellors.profile.activities.group_therapies') }}</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- SCRUM-51: share the profile -- its counsellor always sees this (and why not, until they can);
                 visitors only while it's shareable. -->
            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8" v-if="isCounsellor || shareable">
                <section class="bg-white overflow-hidden shadow-sm sm:rounded-lg" aria-labelledby="share-profile-title">
                    <div class="p-6 text-gray-900">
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
                    </div>
                </section>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8" v-if="!isCounsellor">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-6 text-gray-900">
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
                    </div>
                </div>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8" v-if="isCounsellor">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-6 text-gray-900">
                        <div class="flex justify-between items-center">
                            <div class="capitalize text-lg font-medium text-gray-900">{{ t('counsellors.profile.payouts.title') }}</div>
                            <ProfileEditButton @click="() => showModal('update payout destination')" />
                        </div>
                        <div class="mt-1 text-sm text-gray-600">
                            {{ t('counsellors.profile.payouts.intro') }}
                        </div>
                        <!-- TT-7.10b/SCRUM-468 -->
                        <CommissionFreeNotice class="mt-3" :notice="payoutOverview?.commissionFreeNotice" />

                        <div class="mt-4">
                            <div class="text-sm font-semibold text-gray-700 mb-1">{{ t('counsellors.profile.payouts.destination') }}</div>
                            <div v-if="hasPayoutDestination" class="text-sm text-gray-600">
                                {{ payoutOverview.payoutAccount.type === 'MOBILE_MONEY' ? t('counsellors.profile.payouts.mobile_money') : t('counsellors.profile.payouts.bank_account') }}
                                · {{ payoutOverview.payoutAccount.maskedAccountNumber }}
                                <span v-if="payoutOverview.payoutAccount.bankName"> · {{ payoutOverview.payoutAccount.bankName }}</span>
                                ({{ payoutOverview.payoutAccount.currency }})
                            </div>
                            <div v-else class="text-sm text-amber-700">
                                {{ t('counsellors.profile.payouts.no_destination') }}
                            </div>
                        </div>

                        <div class="mt-4">
                            <div class="text-sm font-semibold text-gray-700 mb-1">{{ t('counsellors.profile.payouts.available') }}</div>
                            <div class="text-lg font-semibold text-gray-900">
                                {{ formatMoney(payoutOverview?.availableAmount, payoutOverview?.currency) }}
                            </div>

                            <div v-if="payoutOverview?.pendingEarnings?.length" class="mt-2 bg-gray-100 rounded p-3">
                                <div
                                    v-for="earning in payoutOverview.pendingEarnings"
                                    :key="earning.id"
                                    class="flex justify-between text-xs text-gray-600 py-1 border-b border-gray-200 last:border-b-0"
                                >
                                    <span>
                                        {{ t('counsellors.profile.payouts.earning', { gross: formatMoney(earning.grossAmount, earning.currency), fee: formatMoney(earning.feeAmount, earning.currency) }) }}
                                        <FeeWaivedBadge
                                            v-if="earning.commissionFree"
                                            class="ml-1"
                                            :label="t('counsellors.profile.payouts.commission_free')"
                                            :amount="earning.waivedFeeAmount"
                                            :currency="earning.currency"
                                        />
                                    </span>
                                    <span class="font-medium">= {{ formatMoney(earning.netAmount, earning.currency) }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="flex justify-between items-center mt-6">
                            <div class="text-xs text-gray-500 max-w-[60%]" v-if="!canTriggerPayout">{{ payoutDisabledReason }}</div>
                            <div v-else></div>

                            <div class="relative">
                                <FormLoader class="mx-auto" :show="triggeringPayout" :text="t('counsellors.profile.payouts.requesting')" />
                                <WarningButton
                                    v-if="isRetryablePayout"
                                    :disabled="!canTriggerPayout"
                                    :busy="triggeringPayout"
                                    @click="confirmingPayout = true"
                                >{{ t('counsellors.profile.payouts.retry') }}</WarningButton>
                                <PrimaryButton
                                    v-else
                                    :disabled="!canTriggerPayout"
                                    :busy="triggeringPayout"
                                    @click="confirmingPayout = true"
                                >{{ t('counsellors.profile.payouts.withdraw') }}</PrimaryButton>
                            </div>
                        </div>

                        <div class="mt-6" v-if="payoutOverview?.payoutHistory?.length">
                            <div class="text-sm font-semibold text-gray-700 mb-1">{{ t('counsellors.profile.payouts.history') }}</div>
                            <div
                                v-for="payout in payoutOverview.payoutHistory"
                                :key="payout.id"
                                class="flex justify-between text-xs text-gray-600 py-1 border-b border-gray-200 last:border-b-0"
                            >
                                <span>{{ formatDate(payout.createdAt) }}</span>
                                <span>{{ formatMoney(payout.amount, payout.currency) }}</span>
                                <span
                                    class="font-medium"
                                    :class="{
                                        'text-green-700': payout.status === 'SUCCEEDED',
                                        'text-red-700': payout.status === 'FAILED',
                                        'text-gray-600': !['SUCCEEDED', 'FAILED'].includes(payout.status),
                                    }"
                                >{{ payoutStatusLabel(payout.status) }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-8" v-if="isCounsellor">
                <div class="bg-red-300 overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-6 text-gray-900">
                        <div class="capitalize text-lg font-medium text-gray-900">{{ t('counsellors.profile.delete.title') }}</div>
                        <div class="mt-1 text-sm text-red-600">
                            {{ t('counsellors.profile.delete.intro') }}
                        </div>

                        <div class="flex justify-end">

                            <DangerButton class="mt-6" @click="() => showModal('delete')">{{ t('counsellors.profile.delete.button') }}</DangerButton>
                        </div>
                    </div>
                </div>
            </div>

            <div class="w-full sm:w-[90%] md:w-[75%] lg:w-[60%] mx-auto sm:px-6 lg:px-8 mt-12">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-6 text-gray-900 text-center text-sm">
                        {{ 
                            isCounsellor
                                ? t('counsellors.profile.farewell_own')
                                : t('counsellors.profile.farewell', { name: counsellor.name })
                        }}
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>

    <Modal
        :show="modalData.show && ['verify', 'delete'].includes(modalData.type)"
        :size="modalData.type == 'delete' ? 'sm' : 'lg'"
        :title="modalData.type == 'delete' ? t('counsellors.profile.delete.dialog_title') : t('counsellors.profile.verify.title')"
        @close="closeModal"
    >
        <div class="p-4 select-none" v-if="modalData.type == 'verify'">

            <div class="p-2 pb-4">
                <CounsellorCreationSteps
                    class="mt-8 p-2"
                    :current-step="2"
                    :light="false"
                />

                <div class="text-gray-600 font-semibold mt-6">{{ t('counsellors.profile.verify.requirements') }}</div>
                <div class="text-sm text-gray-600 mt-1">{{ t('counsellors.profile.verify.requirements_intro') }}</div>
                <div>
                    <FormLoader class="mx-auto" :show="loading" :text="t('counsellors.profile.verify.sending')"/>
                    <form 
                        @submit.prevent="verifyCounsellor"
                    >

                        <div class="p-2 mt-2 mb-4 flex flex-col justify-center items-start">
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
                        
                        <div class="p-2 mt-2 mb-4 flex flex-col justify-center items-start bg-gray-200 rounded">
                            <div class="text-sm text-gray-600 mt-1">{{ t('counsellors.profile.verify.national_id') }}</div>
                            <div class="w-full mt-4 mx-auto max-w-[400px]">
                                <input @change="changeFile" accept=".jpg,.jpeg,.png,.pdf" type="file" name="national_id" id="national_id" class="hidden" ref="nationalIdFile">
                                <InputLabel for="nationalIdNumber" :value="t('counsellors.profile.verify.national_id_number')" />

                                <TextInput
                                    id="nationalIdNumber"
                                    type="text"
                                    class="mt-1 block w-full"
                                    v-model="verifyForm.nationalIdNumber"
                                    autofocus
                                />
                                
                                <InputError class="mt-2" :message="verifyForm.errors.nationalIdNumber" />

                                <div class="flex items-center justify-end my-4">
                                    <div v-if="verifyForm.nationalIdFile" class="text-gray-600 text-sm mr-2">{{ verifyForm.nationalIdFile.name }}</div>

                                    <PrimaryButton @click.prevent="() => {
                                        nationalIdFile.click()
                                    }">
                                        {{verifyForm.nationalIdFile ? t('counsellors.profile.verify.change_file') : t('counsellors.profile.verify.add_file')}}
                                    </PrimaryButton>
                                </div>
                            </div>
                        </div>

                        <div class="w-full mt-4 mx-auto max-w-[700px]">
                            <LicenseAuthoritySection
                                :start="modalData.type == 'verify'"
                                class="bg-gray-200 rounded-sm"
                                @on-data="(data) => {
                                    console.log(data)
                                    verifyForm.licensingAuthorityId = data.licensingAuthorityId
                                    verifyForm.licenseNumber = data.number
                                    verifyForm.licenseFile = data.file
                                    licenseType = data.licenseType
                                }"
                                :addedby="{
                                    type: 'Counsellor',
                                    id: counsellor.id
                                }"
                                :errors="{
                                    file: verifyForm.errors.licenseFile,
                                    number: verifyForm.errors.licenseNumber,
                                }"
                            />
                        </div>

                        <div class="flex items-center justify-end mt-4">

                            <PrimaryButton class="ms-4" :busy="loading">
                                {{ t('counsellors.profile.verify.send') }}
                            </PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>

        </div>
        
        <div class="p-4 select-none" v-if="modalData.type == 'delete'">

            <div>
                <FormLoader class="mx-auto" :show="loading" :text="t('counsellors.profile.delete.deleting')"/>
                <div class="my-6 w-full text-center text-red-700">
                    {{ t('counsellors.profile.delete.confirm') }}
                </div>

                <div class="w-full sm:w-3/4 mx-auto">
                    <InputLabel for="deletePassword" :value="t('counsellors.profile.delete.password_label')" />
                    <TextInput
                        id="deletePassword"
                        ref="deletePasswordInput"
                        v-model="deleteForm.password"
                        type="password"
                        class="mt-1 block w-full"
                        :placeholder="t('counsellors.profile.delete.password_placeholder')"
                        @keyup.enter="deleteCounsellor"
                    />
                    <InputError :message="deleteForm.errors.password" class="mt-2" />
                </div>

                    <div class="flex items-center justify-end mt-4">

                        <SecondaryButton type="button" @click="() => closeModal()" class="ms-4" :disabled="loading">
                            {{ t('counsellors.profile.delete.cancel') }}
                        </SecondaryButton>
                        <form
                            @submit.prevent="deleteCounsellor"
                        >

                            <DangerButton class="ms-4" :busy="loading">
                                {{ t('counsellors.profile.delete.delete') }}
                            </DangerButton>
                        </form>
                    </div>
            </div>
        </div>
    </Modal>

    <ConfirmDialog
        v-if="isCounsellor"
        :show="confirmingPayout"
        :title="isRetryablePayout ? t('counsellors.profile.payouts.confirm.retry_title') : t('counsellors.profile.payouts.confirm.title')"
        :message="t('counsellors.profile.payouts.confirm.message')"
        :confirm-label="t('counsellors.profile.payouts.confirm.confirm', { amount: payoutAmountLabel })"
        variant="primary"
        :busy="triggeringPayout"
        @confirm="triggerPayout"
        @cancel="confirmingPayout = false"
    >
        <dl class="mt-4 space-y-2 rounded-md border border-gray-200 bg-gray-50 p-3 text-sm">
            <div class="flex justify-between gap-4">
                <dt class="text-gray-600">{{ t('counsellors.profile.payouts.confirm.amount') }}</dt>
                <dd class="font-semibold text-gray-900">{{ payoutAmountLabel }}</dd>
            </div>
            <div class="flex justify-between gap-4">
                <dt class="text-gray-600">{{ t('counsellors.profile.payouts.confirm.destination') }}</dt>
                <dd class="text-right text-gray-900 break-words">{{ payoutDestinationLabel }}</dd>
            </div>
        </dl>
    </ConfirmDialog>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />

    <UpdateCounsellorContact
        :counsellor="counsellor"
        :show="modalData.show && modalData.type == 'update contact'"
        @close-modal="() => {
            closeModal()
        }"
    />

    <UpdateCounsellorInformation
        :counsellor="counsellor"
        :show="modalData.show && modalData.type == 'update main'"
        :professions="loadedProfessions?.data ?? []"
        @close-modal="() => {
            closeModal()
        }"
    />

    <UpdateCounsellorPreferences
        :counsellor="counsellor"
        :show="modalData.show && modalData.type == 'update preferences'"
        :cases="loadedCases?.data ?? []"
        :languages="loadedLanguages?.data ?? []"
        :religions="loadedReligions?.data ?? []"
        @close-modal="() => {
            closeModal()
        }"
    />

    <UpdateCounsellorImages
        :counsellor="counsellor"
        :show="modalData.show && modalData.type == 'update images'"
        @close-modal="() => {
            closeModal()
        }"
    />

    <UpdateCounsellorPricing
        :counsellor="counsellor"
        :show="modalData.show && modalData.type == 'update pricing'"
        @close-modal="() => {
            closeModal()
        }"
    />

    <UpdateCounsellorPayoutDestination
        :payout-account="payoutOverview?.payoutAccount"
        :show="modalData.show && modalData.type == 'update payout destination'"
        @close-modal="() => {
            closeModal()
        }"
    />

</template>
