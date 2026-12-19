<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Card from '@/Components/Card.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import Avatar from '@/Components/Avatar.vue';
import Alert from '@/Components/Alert.vue';
import useAlert from '@/Composables/useAlert';
import UpdateOrganizationForm from './Partials/UpdateOrganizationForm.vue';
import CounsellorsSection from './Partials/CounsellorsSection.vue';
import MembersSection from './Partials/MembersSection.vue';
import RequestQueueSection from './Partials/RequestQueueSection.vue';
import AdminsSection from './Partials/AdminsSection.vue';
import SelfApplyLinkPanel from './Partials/SelfApplyLinkPanel.vue';
import PayoutAccountSection from './Partials/PayoutAccountSection.vue';
import PayoutsSection from './Partials/PayoutsSection.vue';
import { t } from '@/Support/i18n';

const props = defineProps({
    organization: {
        type: Object,
        required: true,
    },
    counsellors: {
        type: Object,
        default: null,
    },
    members: {
        type: Object,
        default: null,
    },
    requestQueue: {
        type: Object,
        required: true,
    },
    admins: {
        type: Array,
        required: true,
    },
    // SCRUM-553: whether the viewer is an owner (only owners change the legal name and registration number).
    viewerIsOwner: {
        type: Boolean,
        default: false,
    },
    // SCRUM-544 (P8-4): null unless the organisation revenue share is switched on and this is a provider.
    payoutAccount: {
        type: Object,
        default: null,
    },
    // SCRUM-545 (P8-5): the Payouts section -- null on the same conditions.
    payouts: {
        type: Object,
        default: null,
    },
})

const { alertData, clearAlertData, setAlertData, setSuccessAlertData } = useAlert()

// A computed, not a one-time ref copy -- Inertia's PATCH does update props.organization
// reactively, but a `ref({ ...props.organization })` snapshot taken once at setup would never
// pick that up, leaving the dashboard showing stale data after a save until a hard reload.
const organization = computed(() => props.organization)
const showEditModal = ref(false)

function onOrganizationUpdated() {
    setSuccessAlertData({ message: t('organizations.dashboard.updated') })
}

// The three section Partials each own an independent useAlert() instance (it's deliberately
// non-singleton) -- without forwarding their alerts up to this single rendered <Alert>, those
// calls silently update state nothing displays. Mirrors RequestBadge.vue's existing @alert ->
// parent-owned Alert pattern used elsewhere in this codebase.
function onChildAlert(alert) {
    setAlertData(alert)
}
</script>

<template>
    <Head :title="t('organizations.dashboard.title')" />

    <AuthenticatedLayout>
        <div class="pt-4 pb-12">
            <div class="w-full sm:w-[90%] md:w-[85%] lg:w-[75%] mx-auto px-4 sm:px-6 lg:px-8">
                <Card>
                    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
                        <div class="flex items-center gap-4 min-w-0">
                            <Avatar :size="64" :src="organization.logo ?? ''" :avatar-text="t('organizations.dashboard.logo')" :alt="t('organizations.dashboard.logo_of', { name: organization.name })" />
                            <h1 class="text-2xl sm:text-3xl font-bold text-gray-900 min-w-0 break-words">{{ organization.name }}</h1>
                        </div>
                        <PrimaryButton class="shrink-0" @click="() => showEditModal = true">{{ t('organizations.dashboard.edit_profile') }}</PrimaryButton>
                    </div>

                    <div class="flex flex-wrap gap-2 mb-4">
                        <span class="text-xs font-semibold px-2 py-1 rounded-full" :class="organization.isVerified ? 'bg-green-100 text-green-700' : 'bg-yellow-100 text-yellow-700'">
                            {{ organization.isVerified ? t('organizations.verification.verified') : t('organizations.verification.pending') }}
                        </span>
                        <span v-if="organization.isProvider" class="text-xs font-semibold px-2 py-1 rounded-full bg-blue-100 text-blue-700">{{ t('organizations.dashboard.provider') }}</span>
                        <span v-if="organization.isConsumer" class="text-xs font-semibold px-2 py-1 rounded-full bg-purple-100 text-purple-700">{{ t('organizations.dashboard.consumer') }}</span>
                    </div>

                    <!-- SCRUM-519: what "Verification pending" means -- what waits on it, and that the team does it. -->
                    <p v-if="!organization.isVerified" class="mb-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                        {{ t('organizations.verification.pending_explained') }}
                    </p>

                    <p v-if="organization.description" class="text-gray-700">{{ organization.description }}</p>
                    <p v-else class="text-gray-500 italic">{{ t('organizations.dashboard.no_description') }}</p>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mt-6 text-sm text-gray-600">
                        <div v-if="organization.legalName"><span class="font-semibold">{{ t('organizations.dashboard.legal_name') }}</span> {{ organization.legalName }}</div>
                        <div v-if="organization.registrationNumber"><span class="font-semibold">{{ t('organizations.dashboard.registration_number') }}</span> {{ organization.registrationNumber }}</div>
                        <div v-if="organization.email"><span class="font-semibold">{{ t('organizations.dashboard.email') }}</span> {{ organization.email }}</div>
                        <div v-if="organization.phone"><span class="font-semibold">{{ t('organizations.dashboard.phone') }}</span> {{ organization.phone }}</div>
                    </div>
                </Card>
            </div>

            <div v-if="organization.isProvider" class="w-full sm:w-[90%] md:w-[85%] lg:w-[75%] mx-auto px-4 sm:px-6 lg:px-8 mt-8">
                <CounsellorsSection
                    :organization-id="organization.id"
                    :initial-counsellors="counsellors"
                    :can-take-revenue-share="!!organization.canTakeRevenueShare"
                    @alert="onChildAlert"
                    @invited="() => $refs.requestQueueSection?.reload()"
                    @proposed="() => $refs.requestQueueSection?.reload()"
                />
            </div>

            <div v-if="payoutAccount" class="w-full sm:w-[90%] md:w-[85%] lg:w-[75%] mx-auto px-4 sm:px-6 lg:px-8 mt-8">
                <PayoutAccountSection
                    :organization-id="organization.id"
                    :legal-name="organization.legalName"
                    :section="payoutAccount"
                    @alert="onChildAlert"
                />
            </div>

            <div v-if="payouts" class="w-full sm:w-[90%] md:w-[85%] lg:w-[75%] mx-auto px-4 sm:px-6 lg:px-8 mt-8">
                <PayoutsSection
                    :organization-id="organization.id"
                    :section="payouts"
                    @alert="onChildAlert"
                />
            </div>

            <!-- TT-7.3b-j/SCRUM-241 & TT-7.3b-i/SCRUM-240: both only have meaning for a consumer
                 org (one that can finance its members' engagements) -- mirrors the same isConsumer
                 conditional already governing the Members section immediately below. -->
            <div v-if="organization.isConsumer" class="w-full sm:w-[90%] md:w-[85%] lg:w-[75%] mx-auto px-4 sm:px-6 lg:px-8 mt-8 flex flex-wrap justify-end gap-4">
                <Link
                    :href="route('organizations.payment_instrument', { organizationId: organization.id })"
                    class="text-sm font-semibold text-blue-600 hover:underline"
                >
                    {{ t('organizations.dashboard.payment_method') }}
                </Link>
                <Link
                    :href="route('organizations.reconciliation', { organizationId: organization.id })"
                    class="text-sm font-semibold text-blue-600 hover:underline"
                >
                    {{ t('organizations.dashboard.reconciliation') }}
                    <span v-if="organization.isBillingSuspended" class="ml-1 text-xs font-semibold px-2 py-1 rounded-full bg-red-100 text-red-700">{{ t('organizations.dashboard.suspended') }}</span>
                </Link>
            </div>

            <!-- SCRUM-214: join (self-apply) links, for a consumer org -- right above the members they bring in. -->
            <div v-if="organization.isConsumer" class="w-full sm:w-[90%] md:w-[85%] lg:w-[75%] mx-auto px-4 sm:px-6 lg:px-8 mt-8">
                <SelfApplyLinkPanel :organization="organization" />
            </div>

            <div v-if="organization.isConsumer" class="w-full sm:w-[90%] md:w-[85%] lg:w-[75%] mx-auto px-4 sm:px-6 lg:px-8 mt-8">
                <MembersSection
                    :organization-id="organization.id"
                    :initial-members="members"
                    @alert="onChildAlert"
                    @invited="() => $refs.requestQueueSection?.reload()"
                />
            </div>

            <div class="w-full sm:w-[90%] md:w-[85%] lg:w-[75%] mx-auto px-4 sm:px-6 lg:px-8 mt-8">
                <RequestQueueSection
                    ref="requestQueueSection"
                    :organization-id="organization.id"
                    :initial-requests="requestQueue"
                    @alert="onChildAlert"
                />
            </div>

            <div class="w-full sm:w-[90%] md:w-[85%] lg:w-[75%] mx-auto px-4 sm:px-6 lg:px-8 mt-8">
                <AdminsSection
                    :organization-id="organization.id"
                    :initial-admins="admins"
                    @alert="onChildAlert"
                />
            </div>
        </div>
    </AuthenticatedLayout>

    <UpdateOrganizationForm
        :organization="organization"
        :show="showEditModal"
        :is-owner="viewerIsOwner"
        @close-modal="() => showEditModal = false"
        @updated="onOrganizationUpdated"
    />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
