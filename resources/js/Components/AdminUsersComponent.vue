<template>
    <div v-bind="$attrs">
        <AdminTable
            :columns="columns"
            caption="Users"
            :empty="!rows.length"
            :empty-text="hasListFilters(users.filters) ? 'No users match these filters.' : 'No users found.'"
        >
            <AdminUserRow
                v-for="user in rows"
                :key="user.id"
                :user="user"
                :busy="busyId === user.id"
                @edit="(u) => open('update', u)"
                @delete="askDelete"
                @reset-two-factor="openReset"
                @cancel-reset="cancelReset"
                @resend-invite="askResendInvite"
            />
        </AdminTable>

        <!-- SCRUM-555: numbered pages in the URL (useAdminListFilters), like every other admin list. -->
        <Pagination :meta="users.meta" label="Users pages" @navigate="pager.goToPage" />
    </div>

    <!-- SCRUM-538: deleting an account, on the shared confirmation. -->
    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <MiniModal
        :show="modalData.show && modalData.type == 'resetTwoFactor'"
        :title="`Reset @${selected?.username}'s two-factor sign-in`"
        @close="closeModal"
    >
        <form v-if="selected" @submit.prevent="resetTwoFactor">
            <FormLoader class="mx-auto" :show="saving" :text="'resetting two-factor sign-in'"/>

            <div class="space-y-3 p-2 text-sm text-gray-700">
                <p>
                    Only do this once you're sure it's really them -- for someone who lost both their phone and their
                    recovery codes (follow the identity-check procedure). It turns two-factor sign-in off after a
                    waiting period, unless they cancel it: they can then sign in with their password alone.
                </p>
                <p v-if="selected.emailVerified && !selected.googleOnlyNotice">They're told now, by email with a link to cancel it, and signed out everywhere when it applies.</p>
                <p v-if="!selected.emailVerified && !selected.googleOnlyNotice" class="rounded-md border border-amber-200 bg-amber-50 p-2 text-amber-900">
                    This account has no verified email, so they couldn't cancel it. Reset it on the server instead.
                </p>
                <!-- SCRUM-456: what a reset means when Google is the only way in -- done on the server, which asks to confirm it. -->
                <p v-if="selected.googleOnlyNotice" class="rounded-md border border-amber-200 bg-amber-50 p-2 text-amber-900">{{ selected.googleOnlyNotice }}</p>
                <div>
                    <InputLabel for="reset_two_factor_password" value="Your password" />
                    <TextInput
                        id="reset_two_factor_password"
                        v-model="resetPassword"
                        type="password"
                        class="mt-1 block w-full"
                        autocomplete="current-password"
                    />
                </div>
                <!-- When this administrator has two-factor on, their own code too. -->
                <div v-if="$page.props.auth.user?.twoFactorEnabled">
                    <InputLabel for="reset_two_factor_code" value="A code from your app, or one of your recovery codes" />
                    <TextInput
                        id="reset_two_factor_code"
                        v-model="resetCode"
                        type="text"
                        class="mt-1 block w-full"
                        autocomplete="one-time-code"
                        maxlength="20"
                    />
                </div>
                <div>
                    <InputLabel for="reset_two_factor_reason" value="Ticket number or short note (optional)" />
                    <TextInput
                        id="reset_two_factor_reason"
                        v-model="resetReason"
                        type="text"
                        class="mt-1 block w-full"
                        maxlength="255"
                    />
                    <p class="mt-1 text-xs text-gray-500">Kept with the reset, never shown to them. No health or personal details.</p>
                </div>
                <InputError :message="resetError" />
            </div>

            <div class="flex space-x-2 justify-end items-center w-full p-2">
                <SecondaryButton type="button" @click="() => closeModal()" class="shrink-0">cancel</SecondaryButton>
                <DangerButton type="submit" :disabled="saving || !selected.emailVerified || !!selected.googleOnlyNotice || !resetPassword || ($page.props.auth.user?.twoFactorEnabled && !resetCode)" class="shrink-0">schedule reset</DangerButton>
            </div>
        </form>
    </MiniModal>

    <AdminUserUpdateModal
        v-if="selected"
        :show="modalData.show && modalData.type == 'update'"
        @close="closeModal"
        @updated="updateUser"
        :user="selected"
    />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>

<script setup>
// SCRUM-430: the admin users list as a table (AdminTable / AdminUserRow) with each person's actions
// in their row. SCRUM-555: the page sends the list (`users`: AdminListFilters::toProp(), paged and filtered in the
// URL); this component shows it and owns the modals and the actions -- one set of modals for the whole list, opened
// for the person picked.
import useAuth from "@/Composables/useAuth"
import useAlert from "@/Composables/useAlert"
import useModal from "@/Composables/useModal"
import Alert from "@/Components/Alert.vue"
import AdminTable from "@/Components/Admin/AdminTable.vue"
import AdminUserRow from "@/Components/Admin/AdminUserRow.vue"
import AdminUserUpdateModal from "@/Components/AdminUserUpdateModal.vue"
import { computed, ref, watch } from "vue"
import { router, usePage } from "@inertiajs/vue3"
import useAdminListFilters from "@/Composables/useAdminListFilters"
import { hasListFilters } from "@/Support/adminListFilters"
import Pagination from "./Pagination.vue"
import SecondaryButton from "./SecondaryButton.vue"
import DangerButton from "./DangerButton.vue"
import FormLoader from "./FormLoader.vue"
import MiniModal from "./MiniModal.vue"
import InputLabel from "./InputLabel.vue"
import InputError from "./InputError.vue"
import TextInput from "./TextInput.vue"
import ConfirmDialog from "./ConfirmDialog.vue"
import useConfirm from "@/Composables/useConfirm"

const { goToLogin } = useAuth()
const { alertData, setFailedAlertData, clearAlertData, setSuccessAlertData } = useAlert()
const { modalData, closeModal, showModal } = useModal()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const props = defineProps({
    // { data, meta, filters, options } -- one page of the list.
    users: {
        type: Object,
        required: true,
    },
})

const pager = useAdminListFilters('', { only: ['users'] })

// This page's rows; an edit or reset replaces its row here, a new page or filter replaces them all.
const rows = ref([...props.users.data])
watch(() => props.users, (users) => { rows.value = [...users.data] })

const columns = computed(() => [
    { label: 'User' },
    { label: 'Email' },
    { label: 'Verified' },
    { label: 'Role' },
    { label: 'Status' },
    ...(usePage().props.auth.user?.isSuperAdmin ? [{ label: 'Two-factor' }] : []),
    { label: 'Actions', srOnly: true },
])

const busyId = ref(null)
// The modals' own requests (delete, reset).
const saving = ref(false)
const selected = ref(null)

function open(type, user) {
    selected.value = user
    showModal(type)
}

// The update and reset routes send the row back as the list shows it (UserService::forAdminRow).
function updateUser(user) {
    const index = rows.value.findIndex((u) => u.id == user.id)
    if (index !== -1) rows.value.splice(index, 1, user)
}

// Gone: this page is fetched again, so it fills up from the next one.
function removeUser() {
    router.reload({ only: ['users'], preserveScroll: true })
}

// SCRUM-34c
const resetPassword = ref('')
const resetCode = ref('')
const resetError = ref('')
const resetReason = ref('')

function openReset(user) {
    resetPassword.value = ''
    resetCode.value = ''
    resetReason.value = ''
    resetError.value = ''
    open('resetTwoFactor', user)
}

async function resetTwoFactor() {
    if (saving.value || !selected.value) return
    const user = selected.value
    saving.value = true
    resetError.value = ''

    await axios
    .post(route('admin.users.two_factor.reset', { userId: user.id }), { current_password: resetPassword.value, code: resetCode.value || null, reason: resetReason.value || null })
    .then((res) => {
        setSuccessAlertData({ message: `A reset of ${user.username}'s two-factor sign-in is scheduled. They've been told and can cancel it.` })
        updateUser(res.data.user)
        closeModal()
    })
    .catch((err) => {
        resetError.value = err.response?.data?.errors?.current_password?.[0]
            ?? err.response?.data?.errors?.code?.[0]
            ?? err.response?.data?.message
            ?? 'Something unfortunate happened. Please try again later.'
    })
    .finally(() => {
        resetPassword.value = ''
        resetCode.value = ''
        saving.value = false
    })
}

// SCRUM-424
async function cancelReset(user) {
    if (busyId.value) return
    busyId.value = user.id

    await axios
    .delete(route('admin.users.two_factor.reset.cancel', { userId: user.id }))
    .then((res) => {
        setSuccessAlertData({ message: `The scheduled two-factor reset for ${user.username} is cancelled.` })
        updateUser(res.data.user)
    })
    .catch((err) => {
        setFailedAlertData({ message: err.response?.data?.message ?? 'Something unfortunate happened. Please try again later.' })
    })
    .finally(() => { busyId.value = null })
}

// SCRUM-574 (SCRUM-573): an account the page's "Create user" made -- told here, in the list's one alert. It is the newest,
// so it heads the first page of the unfiltered list.
function accountCreated(user) {
    setSuccessAlertData({ message: `@${user.username}'s account is created. An invite to set their password is on its way to ${user.email}.` })
    router.reload({ only: ['users'], preserveScroll: true })
}

defineExpose({ accountCreated })

// SCRUM-574 (SCRUM-573): a new link to set their password, replacing the last one (super administrators only). Asks
// first; a refusal (sent a moment ago) keeps the dialog open with the reason.
function askResendInvite(user) {
    ask({
        title: `Send @${user.username} a new invite?`,
        message: `We'll email ${user.email} a new link to set their password. Any earlier link stops working.`,
        confirmLabel: 'send invite',
        variant: 'primary',
    }, () => resendInvite(user))
}

async function resendInvite(user) {
    busyId.value = user.id

    try {
        const res = await axios.post(route('admin.account_setup.invites.resend', { userId: user.id }))
        setSuccessAlertData({ message: `A new invite is on its way to ${user.email}.` })
        updateUser(res.data.user)
    } catch (err) {
        goToLogin(err)
        throw err
    } finally {
        busyId.value = null
    }
}

// SCRUM-538: asks first; a refusal keeps the dialog open with the reason.
function askDelete(user) {
    ask({
        title: `Delete @${user.username}'s account?`,
        message: "Their account, and any counsellor profile on it, is closed for good -- you can't undo this.",
        confirmLabel: 'delete account',
    }, () => deleteUser(user))
}

async function deleteUser(user) {
    busyId.value = user.id

    try {
        await axios.delete(route(`admin.users.delete`, { userId: user.id }))
        setSuccessAlertData({
            message: `${user.username}'s account has been deleted.`,
        })
        removeUser()
    } catch (err) {
        goToLogin(err)
        throw err
    } finally {
        busyId.value = null
    }
}
</script>
