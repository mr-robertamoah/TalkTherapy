<script setup>
import { ref } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import Pagination from '@/Components/Pagination.vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import PageSection from '@/Components/PageSection.vue';
import AdminTable from '@/Components/Admin/AdminTable.vue';
import AdminRow from '@/Components/Admin/AdminRow.vue';
import AdminCell from '@/Components/Admin/AdminCell.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import CompensationCounterOfferModal from '@/Components/CompensationCounterOfferModal.vue';
import useConfirm from '@/Composables/useConfirm';
import useFormat from '@/Composables/useFormat';
import { affiliationState, revenueSharePercent } from '@/Support/organizationStatus';
import { t } from '@/Support/i18n';

const props = defineProps({
    organizationId: {
        type: [Number, String],
        required: true,
    },
    initialCounsellors: {
        type: Object,
        required: true,
    },
    // SCRUM-541 (P8-1): a verified provider may propose a share of the counsellor's personal earnings.
    canTakeRevenueShare: {
        type: Boolean,
        default: false,
    },
})

// useAlert() is deliberately non-singleton -- calling it locally here would update state
// nothing renders, since only the parent Show.vue mounts an <Alert>. Emit up instead.
// 'proposed' (SCRUM-519): new terms went out -- the parent reloads the request queue.
const emit = defineEmits(['alert', 'invited', 'proposed'])

const { formatDate, formatMoneyOrDash } = useFormat()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const counsellors = ref([...props.initialCounsellors.data])
const meta = ref(props.initialCounsellors.meta)
const loadingPage = ref(false)
const showInviteModal = ref(false)
const inviting = ref(false)
const selectedCounsellor = ref(null)
const inviteError = ref('')
// SCRUM-519: the affiliation whose terms are being proposed.
const termsFor = ref(null)

const columns = [
    { label: t('organizations.counsellors.column_counsellor') },
    { label: t('organizations.counsellors.column_status') },
    { label: t('organizations.counsellors.column_compensation') },
    { label: t('organizations.counsellors.column_actions'), srOnly: true, class: 'text-right' },
]

const nameOf = (affiliation) => (affiliation.counsellor?.deleted ? t('organizations.counsellors.deleted') : (affiliation.counsellor?.name ?? ''))

// AC7 (SCRUM-159): an affiliation that exists but is PENDING (no agreed terms yet) is a different state from a
// pending Request in the queue below -- worded distinctly here.
function statusLabel(affiliation) {
    return {
        pending: t('organizations.counsellors.status.pending'),
        active: t('organizations.counsellors.status.active'),
        ended: t('organizations.counsellors.status.ended'),
    }[affiliationState(affiliation).status]
}

function negotiationLabel(affiliation) {
    return {
        awaiting_counsellor: t('organizations.counsellors.negotiation.awaiting_counsellor'),
        awaiting_organization: t('organizations.counsellors.negotiation.awaiting_organization'),
    }[affiliationState(affiliation).negotiation] ?? ''
}

function compensationSummary(affiliation) {
    const compensation = affiliation.compensation
    if (!compensation) return t('organizations.counsellors.compensation.none')
    if (compensation.type === 'FREE') return t('organizations.counsellors.compensation.free')
    if (compensation.type === 'FIXED') return formatMoneyOrDash(compensation.amount, compensation.currency)
    if (compensation.type === 'PERCENTAGE') {
        return compensation.basis === 'COUNSELLOR_RATE'
            ? t('organizations.counsellors.compensation.percentage_of_counsellor_rate', { percentage: compensation.percentage })
            : t('organizations.counsellors.compensation.percentage_of_negotiated_rate', { percentage: compensation.percentage })
    }
    return '--'
}

async function goToPage(url) {
    if (!url) return

    loadingPage.value = true
    await axios.get(url)
        .then((res) => {
            counsellors.value = [...res.data.data]
            meta.value = res.data.meta
        })
        .finally(() => {
            loadingPage.value = false
        })
}

function closeInvite() {
    if (inviting.value) return
    showInviteModal.value = false
    selectedCounsellor.value = null
    inviteError.value = ''
}

async function invite() {
    inviteError.value = ''
    inviting.value = true

    await axios.post(route('organizations.counsellors.invite', { organizationId: props.organizationId }), {
        counsellorId: selectedCounsellor.value?.id,
    })
        .then(() => {
            emit('alert', { type: 'success', message: t('organizations.invite.sent') })
            emit('invited')
            showInviteModal.value = false
            selectedCounsellor.value = null
        })
        .catch((err) => {
            inviteError.value = err.response?.data?.message ?? t('organizations.invite.failed')
            emit('alert', { type: 'failed', message: inviteError.value })
        })

    inviting.value = false
}

function replace(updated) {
    counsellors.value = counsellors.value.map((affiliation) => (affiliation.id === updated.id ? { ...affiliation, ...updated } : affiliation))
}

function termsSent() {
    replace({ ...termsFor.value, pendingTerms: { awaiting: 'COUNSELLOR' } })
    termsFor.value = null
    emit('alert', { type: 'success', message: t('organizations.counsellors.terms_sent') })
    emit('proposed')
}

// SCRUM-519: ending is confirmed, with an optional reason the counsellor is told.
function askEnd(affiliation) {
    const name = nameOf(affiliation)

    ask({
        title: t('organizations.counsellors.end_title', { name }),
        message: t('organizations.counsellors.end_message', { name }),
        confirmLabel: t('organizations.counsellors.end_confirm'),
        reason: 'optional',
    }, async (reason) => {
        const res = await axios.post(route('organization_counsellors.end', { organizationCounsellorId: affiliation.id }), { reason })
        replace(res.data.counsellor)
        emit('alert', { type: 'success', message: t('organizations.counsellors.ended') })
    })
}
</script>

<template>
    <PageSection :title="t('organizations.counsellors.title')">
        <template #actions>
            <PrimaryButton @click="() => showInviteModal = true">{{ t('organizations.counsellors.invite') }}</PrimaryButton>
        </template>

        <AdminTable
            :columns="columns"
            :caption="t('organizations.counsellors.caption')"
            :empty="!counsellors.length"
            :empty-text="t('organizations.counsellors.empty')"
        >
            <AdminRow v-for="affiliation in counsellors" :key="affiliation.id">
                <AdminCell :label="t('organizations.counsellors.column_counsellor')">
                    <span class="font-medium text-gray-900">{{ nameOf(affiliation) }}</span>
                </AdminCell>
                <AdminCell :label="t('organizations.counsellors.column_status')">
                    <div>{{ statusLabel(affiliation) }}</div>
                    <div v-if="affiliationState(affiliation).negotiation" class="mt-1 text-xs text-amber-800">{{ negotiationLabel(affiliation) }}</div>
                    <div v-if="affiliation.endedAt" class="mt-1 text-xs text-gray-500">{{ t('organizations.counsellors.ended_on', { date: formatDate(affiliation.endedAt) }) }}</div>
                </AdminCell>
                <AdminCell :label="t('organizations.counsellors.column_compensation')">
                    <div>{{ compensationSummary(affiliation) }}</div>
                    <div v-if="revenueSharePercent(affiliation.compensation?.revenueShareBps)" class="mt-1 text-xs text-gray-600">{{ t('organizations.revenue_share.summary', { percentage: revenueSharePercent(affiliation.compensation.revenueShareBps) }) }}</div>
                </AdminCell>
                <AdminCell actions>
                    <SecondaryButton
                        v-if="affiliationState(affiliation).canSetTerms"
                        :aria-label="t('organizations.counsellors.set_terms_for', { name: nameOf(affiliation) })"
                        @click="() => termsFor = affiliation"
                    >{{ t('organizations.counsellors.set_terms') }}</SecondaryButton>
                    <DangerButton
                        v-if="affiliationState(affiliation).canEnd"
                        type="button"
                        :aria-label="t('organizations.counsellors.end_for', { name: nameOf(affiliation) })"
                        @click="() => askEnd(affiliation)"
                    >{{ t('organizations.counsellors.end') }}</DangerButton>
                </AdminCell>
            </AdminRow>
        </AdminTable>

        <div v-if="loadingPage" class="text-center mt-4 text-sm text-gray-500">{{ t('organizations.loading') }}</div>
        <Pagination v-else-if="counsellors.length" :meta="meta" @navigate="goToPage" />
    </PageSection>

    <Modal :show="showInviteModal" size="md" :title="t('organizations.invite.counsellor_title')" :closeable="!inviting" padded @close="closeInvite">
        <form id="invite-counsellor-form" @submit.prevent="invite">
            <InputLabel for="counsellor" :value="t('organizations.invite.counsellor_label')" />
            <SearchSelect
                id="counsellor"
                v-model="selectedCounsellor"
                search-route="api.counsellors"
                search-param="name"
                :placeholder="t('organizations.invite.counsellor_placeholder')"
                :disabled="inviting"
            />
            <InputError class="mt-2" :message="inviteError" />
        </form>

        <template #footer>
            <SecondaryButton :disabled="inviting" @click="closeInvite">{{ t('organizations.invite.cancel') }}</SecondaryButton>
            <PrimaryButton form="invite-counsellor-form" :busy="inviting" :disabled="!selectedCounsellor">{{ t('organizations.invite.send') }}</PrimaryButton>
        </template>
    </Modal>

    <CompensationCounterOfferModal
        :affiliation="termsFor"
        :counsellor-name="termsFor ? nameOf(termsFor) : ''"
        :allow-revenue-share="canTakeRevenueShare"
        @close="() => termsFor = null"
        @sent="termsSent"
        @alert="(alert) => alert.type === 'failed' && emit('alert', alert)"
    />

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />
</template>
