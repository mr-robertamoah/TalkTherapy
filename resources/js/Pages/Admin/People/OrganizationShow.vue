<script setup>
// SCRUM-526: one organisation's admin page -- what an administrator needs to decide its verification (legal name,
// registration number, contact details, the people who run it) and its billing standing. A waiting verification is
// answered here, through requests.respond (the server checks who may answer, and that a rejection has a reason --
// the organisation's admins are told it).
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import PageSection from '@/Components/PageSection.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import DangerButton from '@/Components/DangerButton.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import Alert from '@/Components/Alert.vue'
import useAlert from '@/Composables/useAlert'
import useConfirm, { failureMessage } from '@/Composables/useConfirm'
import { refreshAdminBadges } from '@/Composables/useAdminBadges'
// SCRUM-525: the shared formatting (Support/format.js), English as before -- administration stays English.
import { formatDate as formatDay, formatMoneyOrDash as formatMoney, NO_VALUE } from '@/Support/format.js'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    organization: { type: Object, required: true },
})

const { alertData, clearAlertData, setSuccessAlertData } = useAlert()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const statusLabels = {
    PENDING: { label: 'waiting', tone: 'amber' },
    ACCEPTED: { label: 'approved', tone: 'green' },
    REJECTED: { label: 'rejected', tone: 'red' },
    INCONSEQUENCIAL: { label: 'closed', tone: 'gray' },
}

function statusOf(request) {
    return statusLabels[request.status] ?? { label: (request.status ?? '').toLowerCase(), tone: 'gray' }
}

const formatDate = (value) => formatDay(value) || NO_VALUE

function personLabel(person) {
    if (!person) return '--'

    return person.username ? `${person.fullName} (@${person.username})` : (person.fullName ?? '--')
}

// Resolves with nothing on success (the page reloads with the new state), or the message to keep in the dialog.
async function respond(response, reason = null) {
    try {
        await axios.post(route('requests.respond', { requestId: props.organization.verification.pendingRequestId }), reason ? { response, reason } : { response })
    } catch (err) {
        // Refused (e.g. answered in another tab): show what's true now, and say why.
        if (err.response?.status === 422) router.reload({ only: ['organization'] })

        return failureMessage(err)
    }

    setSuccessAlertData({ message: response === 'accepted' ? `${props.organization.name} is now verified.` : `The verification was rejected; ${props.organization.name}'s admins have been told why.` })
    refreshAdminBadges({ force: true })
    router.reload({ only: ['organization'] })
}

function askApprove() {
    ask({
        title: 'Approve this organisation?',
        message: `${props.organization.name} is shown as verified, and can take on counsellors and members. Check its legal name and registration number first.`,
        confirmLabel: 'approve',
        variant: 'primary',
    }, () => respond('accepted'))
}

function askReject() {
    ask({
        title: 'Reject this verification?',
        message: `${props.organization.name} stays unverified. Its owner and admins are told, in the app and by email, with your reason.`,
        confirmLabel: 'reject',
        reason: 'required',
        reasonLabel: 'Reason -- the organisation\'s admins will see it',
    }, (reason) => respond('rejected', reason))
}
</script>

<template>
    <Head :title="organization.name" />

    <div class="my-8 w-full max-w-5xl mx-auto space-y-6 px-4">
        <div>
            <Link :href="route('administrator.organizations')" class="inline-flex items-center min-h-[44px] text-sm text-gray-600 underline underline-offset-2 hover:text-gray-900">Back to organisations</Link>
            <div class="flex flex-wrap items-center gap-3">
                <img v-if="organization.logo" :src="organization.logo" alt="" class="w-12 h-12 rounded-md object-cover border border-gray-200">
                <h1 class="text-2xl font-bold text-gray-900 break-words">{{ organization.name }}</h1>
                <AdminStatusPill v-if="organization.verification.pendingRequestId" label="waiting for verification" tone="amber" />
                <AdminStatusPill v-else-if="organization.verification.verifiedAt" label="verified" tone="green" />
                <AdminStatusPill v-else label="not verified" tone="gray" />
            </div>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
        </div>

        <PageSection title="Verification">
            <div v-if="organization.verification.pendingRequestId" class="space-y-3">
                <p class="text-sm text-gray-700">This organisation is waiting to be verified. Check the legal details below against the registry before deciding.</p>
                <div class="flex flex-wrap gap-2">
                    <PrimaryButton @click="askApprove">Approve</PrimaryButton>
                    <DangerButton @click="askReject">Reject</DangerButton>
                </div>
            </div>
            <p v-else-if="organization.verification.verifiedAt" class="text-sm text-gray-700">Verified on {{ formatDate(organization.verification.verifiedAt) }}.</p>
            <p v-else class="text-sm text-gray-700">Not verified, and no verification request is waiting.</p>

            <div v-if="organization.verification.requests.length" class="mt-4">
                <h3 class="text-sm font-semibold text-gray-900">Verification requests</h3>
                <ul class="mt-2 divide-y divide-gray-100 border border-gray-200 rounded-md">
                    <li v-for="request in organization.verification.requests" :key="request.id" class="p-3 text-sm space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <AdminStatusPill :label="statusOf(request).label" :tone="statusOf(request).tone" />
                            <span class="text-gray-600">sent {{ formatDate(request.createdAt) }}</span>
                            <span v-if="request.answeredAt" class="text-gray-600">answered {{ formatDate(request.answeredAt) }}</span>
                            <span v-if="request.respondedBy" class="text-gray-600">by {{ personLabel(request.respondedBy) }}</span>
                        </div>
                        <div class="text-gray-600">Submitted: {{ request.legalName || '--' }}, registration number {{ request.registrationNumber || '--' }}</div>
                        <div v-if="request.rejectionReason" class="text-gray-800 whitespace-pre-line break-words">Reason: {{ request.rejectionReason }}</div>
                    </li>
                </ul>
            </div>
        </PageSection>

        <PageSection title="Legal details">
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                <div>
                    <dt class="text-gray-500">Legal name</dt>
                    <dd class="text-gray-900 break-words">{{ organization.legalName || '--' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Registration number</dt>
                    <dd class="text-gray-900 break-all">{{ organization.registrationNumber || '--' }}</dd>
                </div>
            </dl>
        </PageSection>

        <PageSection title="Profile">
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                <div class="sm:col-span-2">
                    <dt class="text-gray-500">Description</dt>
                    <dd class="text-gray-900 whitespace-pre-line break-words">{{ organization.description || '--' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Email</dt>
                    <dd class="text-gray-900 break-all">{{ organization.email || '--' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Phone</dt>
                    <dd class="text-gray-900">{{ organization.phone || '--' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Kind</dt>
                    <dd class="text-gray-900">{{ [organization.isProvider ? 'provides counsellors' : null, organization.isConsumer ? 'pays for members' : null].filter(Boolean).join(', ') || '--' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Created</dt>
                    <dd class="text-gray-900">{{ formatDate(organization.createdAt) }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Active members</dt>
                    <dd class="text-gray-900">{{ organization.activeMembers }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Active counsellors</dt>
                    <dd class="text-gray-900">{{ organization.activeCounsellors }}</dd>
                </div>
            </dl>
        </PageSection>

        <PageSection title="Admins">
            <ul v-if="organization.admins.length" class="divide-y divide-gray-100 text-sm">
                <li v-for="admin in organization.admins" :key="admin.id" class="py-2 flex flex-wrap items-center justify-between gap-2">
                    <span class="text-gray-900 break-words">{{ personLabel(admin) }}</span>
                    <AdminStatusPill :label="admin.role === 'OWNER' ? 'owner' : 'admin'" :tone="admin.role === 'OWNER' ? 'indigo' : 'gray'" />
                </li>
            </ul>
            <p v-else class="text-sm text-gray-600">No admins.</p>
        </PageSection>

        <PageSection title="Billing">
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                <div>
                    <dt class="text-gray-500">Status</dt>
                    <dd class="text-gray-900">
                        <template v-if="organization.billing.suspendedAt">Suspended since {{ formatDate(organization.billing.suspendedAt) }}</template>
                        <template v-else>Not suspended</template>
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500">Payment method</dt>
                    <dd class="text-gray-900">{{ organization.billing.hasPaymentInstrument ? 'On file' : 'Missing' }}</dd>
                </div>
                <div v-if="organization.billing.suspensionReason" class="sm:col-span-2">
                    <dt class="text-gray-500">Suspension reason</dt>
                    <dd class="text-gray-900 break-words">{{ organization.billing.suspensionReason }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-gray-500">Latest failed invoice</dt>
                    <dd class="text-gray-900">
                        <template v-if="organization.billing.latestFailedInvoice">
                            {{ formatDate(organization.billing.latestFailedInvoice.periodStart) }} &ndash; {{ formatDate(organization.billing.latestFailedInvoice.periodEnd) }}
                            ({{ formatMoney(organization.billing.latestFailedInvoice.amount, organization.billing.latestFailedInvoice.currency) }})
                        </template>
                        <template v-else>None</template>
                    </dd>
                </div>
            </dl>
            <Link
                v-if="organization.billing.suspendedAt || organization.billing.latestFailedInvoice"
                :href="organization.billing.url"
                class="mt-4 inline-flex items-center min-h-[44px] text-sm text-blue-700 underline underline-offset-2 hover:text-blue-900"
            >Resolve on organisation billing</Link>
        </PageSection>
    </div>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <Alert :show="alertData.show" :type="alertData.type" :message="alertData.message" :time="alertData.time" @close="clearAlertData" />
</template>
