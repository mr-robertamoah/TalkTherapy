<script setup>
// SCRUM-577 (SCRUM-573 M4): a super administrator links a guardian to a child directly -- one column, one main button.
// Each person is an existing account (AdminPersonPicker: role minor / guardian_candidate) or a new one (emailed an
// invite to set their own password; a child's account is made only here). The child's date of birth is always typed
// (never shown from their account) and saved as verified, and a reason is required (kept in the account-setup log,
// never sent to the family). Two safeguarding confirmations for an existing child, asked only when they apply (the
// server requires them too): a child with no date of birth on their account (the administrator confirms they are under
// 18 -- always required), and one whose date of birth was already verified (the administrator confirms they are
// replacing it -- only needed when the dates differ, which only the server knows: its error shows by the box). "Review"
// reads both people, the new email addresses and what happens back in a confirmation (ConfirmDialog) -- warning when the
// guardian hasn't used their invite yet -- and only "Link" sends it. The server checks everything again.
// Any error the server sends for a field this form doesn't show is shown at the bottom, never dropped.
import { computed, ref, watch } from 'vue'
import Modal from '@/Components/Modal.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import InputLabel from '@/Components/InputLabel.vue'
import InputError from '@/Components/InputError.vue'
import TextInput from '@/Components/TextInput.vue'
import TextBox from '@/Components/TextBox.vue'
import CountrySelect from '@/Components/CountrySelect.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import AdminPersonPicker from '@/Components/Admin/AdminPersonPicker.vue'
import useErrorHandler from '@/Composables/useErrorHandler'
import useConfirm from '@/Composables/useConfirm'

const props = defineProps({
    show: { type: Boolean, default: false },
    // How long an invite works, in whole days (the server's setting; 0: under a day).
    inviteDays: { type: Number, default: 0 },
})

const emit = defineEmits(['close', 'linked'])
const { setErrorData } = useErrorHandler()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const REASON_MAX = 1000
const MODES = [{ value: 'existing', label: 'Existing account' }, { value: 'new', label: 'New account' }]
const FIELDS = [
    'minor', 'minor.mode', 'minor.id', 'minor.firstName', 'minor.lastName', 'minor.email', 'minor.username',
    'guardian', 'guardian.mode', 'guardian.id', 'guardian.firstName', 'guardian.lastName', 'guardian.email', 'guardian.username', 'guardian.dob', 'guardian.country',
    'minorDob', 'reason', 'confirmNoDobIsMinor', 'replaceVerifiedDob',
]

const blankParty = () => ({ mode: 'existing', person: null, firstName: '', lastName: '', email: '', username: '', dob: '', country: '' })
const minor = ref(blankParty())
const guardian = ref(blankParty())
const minorDob = ref('')
const reason = ref('')
const confirmNoDobIsMinor = ref(false)
const replaceVerifiedDob = ref(false)
const errors = ref({})
// A refusal for no field shown here (shown under the form).
const failure = ref('')
const sending = ref(false)

// The two people the form asks about, in order.
const parties = computed(() => [
    { key: 'minor', model: minor.value, title: 'Child', role: 'minor' },
    { key: 'guardian', model: guardian.value, title: 'Guardian', role: 'guardian_candidate' },
])

// The safeguarding confirmations, only for a picked child they apply to.
const pickedChild = computed(() => (minor.value.mode === 'existing' ? minor.value.person : null))
const childHasNoDob = computed(() => pickedChild.value?.age_band === 'no_dob')
const childDobVerified = computed(() => !!pickedChild.value?.dob_verified)

const ymd = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
const yearsAgo = (years, plusDays = 0) => {
    const today = new Date()

    return ymd(new Date(today.getFullYear() - years, today.getMonth(), today.getDate() + plusDays))
}
// The date pickers' limits (the server decides): a child born after today 18 years ago, up to yesterday; a guardian on
// or before today 18 years ago.
const minorEarliest = computed(() => yearsAgo(18, 1))
const yesterday = computed(() => yearsAgo(0, -1))
const adultLatest = computed(() => yearsAgo(18))

watch(() => props.show, (open) => {
    if (!open) return
    minor.value = blankParty()
    guardian.value = blankParty()
    minorDob.value = ''
    reason.value = ''
    confirmNoDobIsMinor.value = false
    replaceVerifiedDob.value = false
    errors.value = {}
    failure.value = ''
})

// A different child picked: their confirmations start unticked.
watch(pickedChild, () => {
    confirmNoDobIsMinor.value = false
    replaceVerifiedDob.value = false
})

function close() {
    if (!sending.value) emit('close')
}

const fullName = (party) => (party.mode === 'existing' ? party.person?.name : `${party.firstName} ${party.lastName}`.trim()) || ''
const lifetime = computed(() => (props.inviteDays === 1 ? '1 day' : (props.inviteDays > 1 ? `${props.inviteDays} days` : 'a limited time')))
const formatDate = (value) => (value ? new Date(`${value}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' }) : '')

// What the confirmation lists: who, the date of birth, the invites, and the consequences.
const summary = computed(() => {
    const childName = fullName(minor.value) || 'the child'
    const guardianName = fullName(guardian.value) || 'the guardian'
    const invites = [minor.value, guardian.value].filter((party) => party.mode === 'new').map((party) => ({ name: fullName(party), email: party.email.trim() }))

    return {
        childName,
        guardianName,
        dob: formatDate(minorDob.value),
        invites,
        guardianWaiting: guardian.value.mode === 'new' || !!guardian.value.person?.invite_pending,
        noDob: childHasNoDob.value,
        replacesVerified: childDobVerified.value,
    }
})

// Checks what the browser can (the server checks it all again) so the confirmation only opens on a complete form.
function missing() {
    const found = {}
    const party = (key, value) => {
        if (value.mode === 'existing') {
            if (!value.person) found[`${key}.id`] = key === 'minor' ? 'Choose the child.' : 'Choose the guardian.'
            return
        }
        if (!value.firstName.trim()) found[`${key}.firstName`] = 'Enter a first name.'
        if (!value.lastName.trim()) found[`${key}.lastName`] = 'Enter a last name.'
        if (!value.email.trim()) found[`${key}.email`] = 'Enter an email address for the invite.'
        if (key === 'guardian' && !value.dob) found['guardian.dob'] = 'Enter the guardian\'s date of birth.'
    }
    party('minor', minor.value)
    party('guardian', guardian.value)
    if (!minorDob.value) found.minorDob = 'Enter the child\'s date of birth.'
    if (!reason.value.trim()) found.reason = 'Say why you are making this link.'
    if (childHasNoDob.value && !confirmNoDobIsMinor.value) found.confirmNoDobIsMinor = 'Confirm that this child is under 18.'

    return found
}

function review() {
    if (sending.value) return
    failure.value = ''
    errors.value = missing()
    if (Object.keys(errors.value).length) return

    ask({
        title: 'Link this guardian?',
        message: `${summary.value.guardianName} will become a guardian of ${summary.value.childName}.`,
        confirmLabel: 'Link guardian',
        cancelLabel: 'Go back and edit',
        variant: 'primary',
    }, send)
}

const payloadFor = (party, withAdultFields) => {
    if (party.mode === 'existing') return { mode: 'existing', id: party.person?.id }

    return {
        mode: 'new',
        firstName: party.firstName,
        lastName: party.lastName,
        email: party.email.trim(),
        username: party.username.trim() || null,
        ...(withAdultFields ? { dob: party.dob, country: party.country || null } : {}),
    }
}

// Field errors close the confirmation and show beside their fields; any other refusal stays in it.
async function send() {
    sending.value = true

    try {
        const res = await axios.post(route('admin.account_setup.guardianships.store'), {
            minor: payloadFor(minor.value, false),
            guardian: payloadFor(guardian.value, true),
            minorDob: minorDob.value,
            reason: reason.value.trim(),
            confirmNoDobIsMinor: childHasNoDob.value && confirmNoDobIsMinor.value,
            replaceVerifiedDob: childDobVerified.value && replaceVerifiedDob.value,
        })
        emit('linked', res.data.guardianship)
    } catch (err) {
        const fieldErrors = err.response?.data?.errors
        if (!fieldErrors) return err.response?.data?.message ?? 'Something went wrong. Please try again.'
        setErrorData(errors, fieldErrors, FIELDS)
        failure.value = Object.entries(fieldErrors)
            .filter(([key]) => !FIELDS.includes(key))
            .map(([, messages]) => (Array.isArray(messages) ? messages[0] : messages))
            .join(' ')
    } finally {
        sending.value = false
    }
}

function setMode(party, mode) {
    party.mode = mode
    errors.value = {}
    failure.value = ''
}
</script>

<template>
    <Modal :show="show" size="md" title="Link a guardian" :closeable="!sending" padded @close="close">
        <form v-if="show" id="admin-link-guardian-form" class="space-y-6" novalidate @submit.prevent="review">
            <p class="text-sm text-gray-600">
                Makes someone a guardian of a child (under 18) straight away -- no request to accept. A new account is
                emailed an invite to choose its own password; it works for {{ lifetime }}.
            </p>

            <fieldset v-for="party in parties" :key="party.key" class="space-y-4">
                <legend class="text-base font-semibold text-gray-900">{{ party.title }}</legend>

                <div class="grid grid-cols-2 gap-2" role="group" :aria-label="`${party.title}: existing or new account`">
                    <button
                        v-for="mode in MODES"
                        :key="mode.value"
                        type="button"
                        class="min-h-[44px] px-3 text-sm rounded-md border transition duration-75 focus:outline-none focus:ring-2 focus:ring-gray-500 focus:ring-offset-1"
                        :class="party.model.mode === mode.value ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50'"
                        :aria-pressed="party.model.mode === mode.value ? 'true' : 'false'"
                        :disabled="sending"
                        @click="setMode(party.model, mode.value)"
                    >{{ mode.label }}</button>
                </div>

                <div v-if="party.model.mode === 'existing'">
                    <InputLabel :for="`link_${party.key}_person`" :value="party.key === 'minor' ? 'Find the child' : 'Find the guardian'" />
                    <AdminPersonPicker :id="`link_${party.key}_person`" v-model="party.model.person" :role="party.role" class="mt-1" :disabled="sending" />
                    <p class="mt-1 text-xs text-gray-500">
                        {{ party.key === 'minor' ? 'Only people under 18 (or with no date of birth) are shown.' : 'Only adults who aren\'t administrators or suspended are shown.' }}
                    </p>
                    <InputError class="mt-2" :message="errors[`${party.key}.id`]" />
                </div>

                <template v-else>
                    <div>
                        <InputLabel :for="`link_${party.key}_first_name`" value="First name" />
                        <TextInput :id="`link_${party.key}_first_name`" v-model="party.model.firstName" type="text" class="mt-1 block w-full" autocomplete="off" maxlength="255" required />
                        <InputError class="mt-2" :message="errors[`${party.key}.firstName`]" />
                    </div>
                    <div>
                        <InputLabel :for="`link_${party.key}_last_name`" value="Last name" />
                        <TextInput :id="`link_${party.key}_last_name`" v-model="party.model.lastName" type="text" class="mt-1 block w-full" autocomplete="off" maxlength="255" required />
                        <InputError class="mt-2" :message="errors[`${party.key}.lastName`]" />
                    </div>
                    <div>
                        <InputLabel :for="`link_${party.key}_email`" value="Email" />
                        <TextInput :id="`link_${party.key}_email`" v-model="party.model.email" type="email" class="mt-1 block w-full" autocomplete="off" maxlength="255" required />
                        <p class="mt-1 text-xs text-gray-500">The invite goes here -- check it carefully.</p>
                        <InputError class="mt-2" :message="errors[`${party.key}.email`]" />
                    </div>
                    <div v-if="party.key === 'guardian'">
                        <InputLabel for="link_guardian_dob" value="Guardian's date of birth" />
                        <TextInput id="link_guardian_dob" v-model="party.model.dob" type="date" class="mt-1 block w-full" :max="adultLatest" required />
                        <InputError class="mt-2" :message="errors['guardian.dob']" />
                    </div>
                    <div>
                        <InputLabel :for="`link_${party.key}_username`" value="Username (optional)" />
                        <TextInput :id="`link_${party.key}_username`" v-model="party.model.username" type="text" class="mt-1 block w-full" autocomplete="off" maxlength="255" />
                        <p class="mt-1 text-xs text-gray-500">Leave it empty and we'll make one from their name.</p>
                        <InputError class="mt-2" :message="errors[`${party.key}.username`]" />
                    </div>
                    <div v-if="party.key === 'guardian'">
                        <InputLabel for="link_guardian_country" value="Country (optional)" />
                        <CountrySelect v-model="party.model.country" input-id="link_guardian_country" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="errors['guardian.country']" />
                    </div>
                </template>

                <div v-if="party.key === 'minor'">
                    <InputLabel for="link_minor_dob" value="Child's date of birth" />
                    <TextInput id="link_minor_dob" v-model="minorDob" type="date" class="mt-1 block w-full" :min="minorEarliest" :max="yesterday" required aria-describedby="link_minor_dob_hint" />
                    <p id="link_minor_dob_hint" class="mt-1 text-xs text-gray-500">Always enter it, from a document you have seen. It is saved on their account as verified and must make them under 18.</p>
                    <InputError class="mt-2" :message="errors.minorDob" />
                </div>

                <div v-if="party.key === 'minor' && childHasNoDob" class="rounded-md border border-red-200 bg-red-50 px-3 py-3 text-sm text-red-900">
                    <p class="font-medium">This account has no date of birth.</p>
                    <p class="mt-1">Only link them if you are sure they are under 18 -- the date you enter becomes their verified date of birth.</p>
                    <label class="mt-2 flex items-start gap-2">
                        <input v-model="confirmNoDobIsMinor" type="checkbox" class="mt-0.5 rounded border-gray-300 text-gray-800 focus:ring-gray-500" />
                        <span>I confirm this person is under 18.</span>
                    </label>
                    <InputError class="mt-2" :message="errors.confirmNoDobIsMinor" />
                </div>

                <div v-if="party.key === 'minor' && childDobVerified" class="rounded-md border border-amber-200 bg-amber-50 px-3 py-3 text-sm text-amber-900">
                    <p class="font-medium">Their date of birth was already verified.</p>
                    <p class="mt-1">If the date you enter is different, it replaces the verified one.</p>
                    <label class="mt-2 flex items-start gap-2">
                        <input v-model="replaceVerifiedDob" type="checkbox" class="mt-0.5 rounded border-gray-300 text-gray-800 focus:ring-gray-500" />
                        <span>I'm replacing a verified date of birth if it differs.</span>
                    </label>
                    <InputError class="mt-2" :message="errors.replaceVerifiedDob" />
                </div>
            </fieldset>

            <div>
                <InputLabel for="link_reason" value="Reason" />
                <TextBox id="link_reason" v-model="reason" rows="3" class="mt-1 block w-full" :maxlength="REASON_MAX" required aria-describedby="link_reason_hint" />
                <p id="link_reason_hint" class="mt-1 text-xs text-gray-500">Kept in the account-setup log. The family is never shown it.</p>
                <InputError class="mt-2" :message="errors.reason" />
            </div>

            <InputError :message="failure" />
        </form>

        <template #footer>
            <SecondaryButton :disabled="sending" @click="close">Cancel</SecondaryButton>
            <PrimaryButton form="admin-link-guardian-form" :busy="sending">Review link</PrimaryButton>
        </template>
    </Modal>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel">
        <ul class="mt-3 space-y-2 text-sm text-gray-700 list-disc pl-5">
            <li>{{ summary.childName }}'s date of birth is saved as <span class="font-medium">{{ summary.dob }}</span>, marked verified.</li>
            <li v-for="invite in summary.invites" :key="invite.email">An invite to {{ invite.name }} is emailed to <span class="font-medium break-all">{{ invite.email }}</span> -- is this address right?</li>
            <li v-if="summary.noDob">Their account had no date of birth: you confirmed they are under 18.</li>
            <li v-if="summary.replacesVerified">This replaces a date of birth that was already verified, if the dates differ.</li>
            <li>{{ summary.childName }} and their guardians are told TalkTherapy's administration made the link (never your reason).</li>
            <li>Undoing a link isn't available here yet.</li>
        </ul>
        <p v-if="summary.guardianWaiting" class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
            {{ summary.guardianName }} hasn't accepted their invite yet. They are linked now and can act as a guardian once they set their password.
        </p>
    </ConfirmDialog>
</template>
