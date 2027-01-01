<script setup>
import { ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import Checkbox from '@/Components/Checkbox.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import Pagination from '@/Components/Pagination.vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import PageSection from '@/Components/PageSection.vue';
import AdminTable from '@/Components/Admin/AdminTable.vue';
import AdminRow from '@/Components/Admin/AdminRow.vue';
import AdminCell from '@/Components/Admin/AdminCell.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import useConfirm from '@/Composables/useConfirm';
import useErrorHandler from '@/Composables/useErrorHandler';
import useFormat from '@/Composables/useFormat';
import { billingMode, billingPayload, membershipState } from '@/Support/organizationStatus';
import { t } from '@/Support/i18n';

const props = defineProps({
    organizationId: {
        type: [Number, String],
        required: true,
    },
    initialMembers: {
        type: Object,
        required: true,
    },
})

// useAlert() is deliberately non-singleton -- calling it locally here would update state
// nothing renders, since only the parent Show.vue mounts an <Alert>. Emit up instead.
const emit = defineEmits(['alert', 'invited'])
const { setErrorData } = useErrorHandler()
const { formatDate, formatMoney } = useFormat()
// SCRUM-595: the group place cap's currency choices (config('currencies.supported'), shared by Inertia).
const supportedCurrencies = usePage().props.supportedCurrencies ?? []
const defaultCurrency = supportedCurrencies.includes('GHS') ? 'GHS' : (supportedCurrencies[0] ?? '')
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const members = ref([...props.initialMembers.data])
const meta = ref(props.initialMembers.meta)
const loadingPage = ref(false)

const showInviteModal = ref(false)
const inviting = ref(false)
const selectedUser = ref(null)
const inviteError = ref('')

const billingConfigMember = ref(null)
const billingForm = ref({ mode: 'RETAINER', per: 'PER_THERAPY', includeGroupTherapies: true, groupPlaceCap: '', groupPlaceCapCurrency: defaultCurrency })

// SCRUM-595: a member's group place cap in words (minor units from the server), or that groups aren't covered without one.
// SCRUM-616: on either mode a group place is paid per use, when the member chooses it (never by the retainer itself).
function groupCapWords(config) {
    if (!config?.includeGroupTherapies) return ''
    if (config.groupPlaceCapAmount == null) return t('organizations.members.billing.group_cap_none')

    return t('organizations.members.billing.group_cap_set', { amount: formatMoney(config.groupPlaceCapAmount, config.groupPlaceCapCurrency) })
}
const savingBillingConfig = ref(false)
const billingErrors = ref({})

const columns = [
    { label: t('organizations.members.column_member') },
    { label: t('organizations.members.column_status') },
    { label: t('organizations.members.column_billing') },
    { label: t('organizations.members.column_actions'), srOnly: true, class: 'text-right' },
]

const nameOf = (member) => (member.user?.deleted ? t('organizations.members.deleted') : (member.user?.fullName ?? member.user?.username ?? ''))

function statusLabel(member) {
    return membershipState(member).status === 'active' ? t('organizations.members.status.active') : t('organizations.members.status.ended')
}

// SCRUM-520: billing as words, each with one line on what it means for the organisation.
const BILLING = {
    none: () => [t('organizations.members.billing.none'), t('organizations.members.billing.none_help')],
    retainer: () => [t('organizations.members.billing.retainer'), t('organizations.members.billing.retainer_help')],
    pay_per_use_therapy: () => [t('organizations.members.billing.pay_per_use_therapy'), t('organizations.members.billing.pay_per_use_therapy_help')],
    pay_per_use_session: () => [t('organizations.members.billing.pay_per_use_session'), t('organizations.members.billing.pay_per_use_session_help')],
}

const billingWords = (config) => BILLING[billingMode(config)]()

async function goToPage(url) {
    if (!url) return

    loadingPage.value = true
    await axios.get(url)
        .then((res) => {
            members.value = [...res.data.data]
            meta.value = res.data.meta
        })
        .finally(() => {
            loadingPage.value = false
        })
}

function closeInvite() {
    if (inviting.value) return
    showInviteModal.value = false
    selectedUser.value = null
    inviteError.value = ''
}

async function invite() {
    inviteError.value = ''
    inviting.value = true

    await axios.post(route('organizations.members.invite', { organizationId: props.organizationId }), {
        userId: selectedUser.value?.id,
    })
        .then(() => {
            emit('alert', { type: 'success', message: t('organizations.invite.sent') })
            emit('invited')
            showInviteModal.value = false
            selectedUser.value = null
        })
        .catch((err) => {
            inviteError.value = err.response?.data?.message ?? t('organizations.invite.failed')
            emit('alert', { type: 'failed', message: inviteError.value })
        })

    inviting.value = false
}

function openBillingConfig(member) {
    billingConfigMember.value = member
    billingForm.value = {
        mode: member.billingConfig?.mode ?? 'RETAINER',
        per: member.billingConfig?.per ?? 'PER_THERAPY',
        includeGroupTherapies: member.billingConfig?.includeGroupTherapies ?? true,
        // The form takes major units (what people type); the server keeps minor units.
        groupPlaceCap: member.billingConfig?.groupPlaceCapAmount != null ? member.billingConfig.groupPlaceCapAmount / 100 : '',
        groupPlaceCapCurrency: member.billingConfig?.groupPlaceCapCurrency ?? defaultCurrency,
    }
    billingErrors.value = {}
}

function closeBillingConfig() {
    if (!savingBillingConfig.value) billingConfigMember.value = null
}

async function saveBillingConfig() {
    savingBillingConfig.value = true
    billingErrors.value = {}

    await axios.post(route('organization_members.billing_configs.store', { organizationMemberId: billingConfigMember.value.id }), billingPayload(billingForm.value))
        .then((res) => {
            const member = members.value.find((m) => m.id === billingConfigMember.value.id)
            if (member) member.billingConfig = res.data.billingConfig ?? res.data
            emit('alert', { type: 'success', message: t('organizations.members.billing.saved') })
            billingConfigMember.value = null
        })
        .catch((err) => {
            // Laravel's validation shape is {field: [messages]} -- setErrorData unwraps each to
            // a plain string InputError can render, rather than displaying the raw array.
            if (err.response?.data?.errors) {
                setErrorData(billingErrors, err.response.data.errors, ['mode', 'per', 'includeGroupTherapies', 'groupPlaceCap', 'groupPlaceCapCurrency'])
            }
            emit('alert', { type: 'failed', message: err.response?.data?.message ?? t('organizations.members.billing.failed') })
        })

    savingBillingConfig.value = false
}

// SCRUM-519: ending is confirmed, with an optional reason the member is told.
function askEnd(member) {
    const name = nameOf(member)

    ask({
        title: t('organizations.members.end_title', { name }),
        message: t('organizations.members.end_message', { name }),
        confirmLabel: t('organizations.members.end_confirm'),
        reason: 'optional',
    }, async (reason) => {
        const res = await axios.post(route('organization_members.end', { organizationMemberId: member.id }), { reason })
        members.value = members.value.map((m) => (m.id === member.id ? { ...m, ...res.data.member } : m))
        emit('alert', { type: 'success', message: t('organizations.members.ended') })
    })
}
</script>

<template>
    <PageSection :title="t('organizations.members.title')">
        <template #actions>
            <PrimaryButton @click="() => showInviteModal = true">{{ t('organizations.members.invite') }}</PrimaryButton>
        </template>

        <AdminTable
            :columns="columns"
            :caption="t('organizations.members.caption')"
            :empty="!members.length"
            :empty-text="t('organizations.members.empty')"
        >
            <AdminRow v-for="member in members" :key="member.id">
                <AdminCell :label="t('organizations.members.column_member')">
                    <span class="font-medium text-gray-900">{{ nameOf(member) }}</span>
                </AdminCell>
                <AdminCell :label="t('organizations.members.column_status')">
                    <div>{{ statusLabel(member) }}</div>
                    <div v-if="member.endedAt" class="mt-1 text-xs text-gray-500">{{ t('organizations.members.ended_on', { date: formatDate(member.endedAt) }) }}</div>
                </AdminCell>
                <AdminCell :label="t('organizations.members.column_billing')">
                    <div>{{ billingWords(member.billingConfig)[0] }}</div>
                    <div class="mt-1 text-xs text-gray-600">{{ billingWords(member.billingConfig)[1] }}</div>
                    <div v-if="groupCapWords(member.billingConfig)" class="mt-1 text-xs text-gray-600">{{ groupCapWords(member.billingConfig) }}</div>
                </AdminCell>
                <AdminCell actions>
                    <SecondaryButton
                        v-if="membershipState(member).canEditBilling"
                        :aria-label="t('organizations.members.edit_billing_for', { name: nameOf(member) })"
                        @click="() => openBillingConfig(member)"
                    >{{ t('organizations.members.edit_billing') }}</SecondaryButton>
                    <DangerButton
                        v-if="membershipState(member).canEnd"
                        type="button"
                        :aria-label="t('organizations.members.end_for', { name: nameOf(member) })"
                        @click="() => askEnd(member)"
                    >{{ t('organizations.members.end') }}</DangerButton>
                </AdminCell>
            </AdminRow>
        </AdminTable>

        <div v-if="loadingPage" class="text-center mt-4 text-sm text-gray-500">{{ t('organizations.loading') }}</div>
        <Pagination v-else-if="members.length" :meta="meta" @navigate="goToPage" />
    </PageSection>

    <Modal :show="showInviteModal" size="md" :title="t('organizations.invite.member_title')" :closeable="!inviting" padded @close="closeInvite">
        <form id="invite-member-form" @submit.prevent="invite">
            <InputLabel for="user" :value="t('organizations.invite.member_label')" />
            <SearchSelect
                id="user"
                v-model="selectedUser"
                search-route="api.users"
                :placeholder="t('organizations.invite.member_placeholder')"
                :disabled="inviting"
            />
            <InputError class="mt-2" :message="inviteError" />
        </form>

        <template #footer>
            <SecondaryButton :disabled="inviting" @click="closeInvite">{{ t('organizations.invite.cancel') }}</SecondaryButton>
            <PrimaryButton form="invite-member-form" :busy="inviting" :disabled="!selectedUser">{{ t('organizations.invite.send') }}</PrimaryButton>
        </template>
    </Modal>

    <Modal
        :show="!!billingConfigMember"
        size="md"
        :title="billingConfigMember ? t('organizations.members.billing.title_for', { name: nameOf(billingConfigMember) }) : t('organizations.members.billing.title')"
        :closeable="!savingBillingConfig"
        padded
        @close="closeBillingConfig"
    >
        <form v-if="billingConfigMember" id="billing-config-form" class="space-y-4" @submit.prevent="saveBillingConfig">
            <div>
                <InputLabel for="mode" :value="t('organizations.members.billing.mode')" />
                <select id="mode" v-model="billingForm.mode" aria-describedby="billing-mode-help" class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm">
                    <option value="RETAINER">{{ t('organizations.members.billing.retainer') }}</option>
                    <option value="PAY_PER_USE">{{ t('organizations.members.billing.pay_per_use') }}</option>
                </select>
                <p id="billing-mode-help" class="mt-1 text-xs text-gray-600">{{ billingWords(billingForm)[1] }}</p>
                <InputError class="mt-2" :message="billingErrors.mode" />
            </div>

            <div v-if="billingForm.mode === 'PAY_PER_USE'">
                <InputLabel for="per" :value="t('organizations.members.billing.per')" />
                <select id="per" v-model="billingForm.per" class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm">
                    <option value="PER_THERAPY">{{ t('organizations.members.billing.per_therapy') }}</option>
                    <option value="PER_SESSION">{{ t('organizations.members.billing.per_session') }}</option>
                </select>
                <InputError class="mt-2" :message="billingErrors.per" />
            </div>

            <!-- SCRUM-616 (decision A): group places are paid per use only -- on a retainer too, when the member chooses it;
                 the retainer itself covers one-to-one therapy alone. Said plainly for a retainer. -->
            <p v-if="billingForm.mode === 'RETAINER'" class="text-xs text-gray-600">{{ t('organizations.members.billing.retainer_groups_help') }}</p>
            <div class="flex items-center">
                <Checkbox id="includeGroupTherapies" :checked="billingForm.includeGroupTherapies" @update:checked="(val) => billingForm.includeGroupTherapies = val" />
                <InputLabel for="includeGroupTherapies" :value="t('organizations.members.billing.include_groups')" class="ml-2" />
            </div>

            <!-- SCRUM-595: the most paid for one member's place in a group; without it no group is covered. -->
            <div v-if="billingForm.includeGroupTherapies">
                <div class="flex items-start gap-2">
                    <div class="w-[30%] max-w-[100px] shrink-0">
                        <InputLabel for="groupPlaceCapCurrency" :value="t('organizations.members.billing.group_cap_currency')" />
                        <select id="groupPlaceCapCurrency" v-model="billingForm.groupPlaceCapCurrency" class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm">
                            <option v-for="code in supportedCurrencies" :key="code" :value="code">{{ code }}</option>
                        </select>
                    </div>
                    <div class="flex-1 min-w-0">
                        <InputLabel for="groupPlaceCap" :value="t('organizations.members.billing.group_cap')" />
                        <MoneyInput id="groupPlaceCap" v-model="billingForm.groupPlaceCap" class="mt-1 block w-full" aria-describedby="group-cap-help" />
                    </div>
                </div>
                <p id="group-cap-help" class="mt-1 text-xs text-gray-600">{{ t('organizations.members.billing.group_cap_help') }}</p>
                <InputError class="mt-2" :message="billingErrors.groupPlaceCap" />
                <InputError class="mt-2" :message="billingErrors.groupPlaceCapCurrency" />
            </div>
        </form>

        <template #footer>
            <SecondaryButton :disabled="savingBillingConfig" @click="closeBillingConfig">{{ t('organizations.members.billing.cancel') }}</SecondaryButton>
            <PrimaryButton form="billing-config-form" :busy="savingBillingConfig">{{ t('organizations.members.billing.save') }}</PrimaryButton>
        </template>
    </Modal>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />
</template>
