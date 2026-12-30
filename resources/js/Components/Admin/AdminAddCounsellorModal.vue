<script setup>
// SCRUM-576 (SCRUM-573 M3): a super administrator makes someone a verified counsellor in one go -- one column, one main
// button. Who: someone with an account (AdminPersonPicker, adults who aren't counsellors, administrators or suspended)
// or a new person (the "Create user" fields: their account is made and they're emailed an invite to set a password).
// Then a profession, an optional phone and a reason (administrators only; never shown to the counsellor). No licences:
// the administrator vouches for them. A confirmation reads back who becomes a verified counsellor -- the email for a
// new person, and a warning when someone picked hasn't used their invite yet. The server checks everything again.
import { computed, ref, watch } from 'vue'
import Modal from '@/Components/Modal.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import InputLabel from '@/Components/InputLabel.vue'
import InputError from '@/Components/InputError.vue'
import TextInput from '@/Components/TextInput.vue'
import TextBox from '@/Components/TextBox.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import AdminPersonPicker from '@/Components/Admin/AdminPersonPicker.vue'
import AdminNewPersonFields from '@/Components/Admin/AdminNewPersonFields.vue'
import useErrorHandler from '@/Composables/useErrorHandler'
import useConfirm from '@/Composables/useConfirm'
import { NEW_PERSON_FIELDS, blankNewPerson, newPersonPayload } from '@/Support/adminNewPerson'

const props = defineProps({
    show: { type: Boolean, default: false },
    // [{ id, name }]
    professions: { type: Array, default: () => [] },
    // How long a new person's invite works, in whole days (0: under a day).
    inviteDays: { type: Number, default: 0 },
    // { min, max } -- the reason's length, from the server (CounsellorVerification::REASON_MIN/MAX).
    reasonLimits: { type: Object, required: true },
})

const emit = defineEmits(['close', 'created'])
const { setErrorData } = useErrorHandler()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const MODES = [
    { value: 'existing', label: 'Has an account' },
    { value: 'new', label: 'New person' },
]
const FIELDS = [...NEW_PERSON_FIELDS, 'mode', 'userId', 'professionId', 'phone', 'reason']

const mode = ref('existing')
const person = ref(null)
const newPerson = ref(blankNewPerson())
const details = ref({ professionId: '', phone: '', reason: '' })
const errors = ref({})
const failure = ref('')
const sending = ref(false)

watch(() => props.show, (open) => {
    if (!open) return
    mode.value = 'existing'
    person.value = null
    newPerson.value = blankNewPerson()
    details.value = { professionId: '', phone: '', reason: '' }
    errors.value = {}
    failure.value = ''
})

function close() {
    if (!sending.value) emit('close')
}

const lifetime = computed(() => (props.inviteDays === 1 ? 'it works for 1 day' : (props.inviteDays > 1 ? `it works for ${props.inviteDays} days` : 'it works for a limited time')))
const professionName = computed(() => props.professions.find((p) => String(p.id) === String(details.value.professionId))?.name ?? '')
const newName = computed(() => `${newPerson.value.firstName} ${newPerson.value.lastName}`.trim())

// What the confirmation says: who becomes a verified counsellor, and for a new person where the invite goes.
const summary = computed(() => {
    const who = mode.value === 'new' ? (newName.value || 'This new person') : (person.value?.name ?? '')
    const as = professionName.value ? ` as ${professionName.value}` : ''

    return mode.value === 'new'
        ? `${who} gets an account and becomes a verified counsellor${as}. An invite will be sent to ${newPerson.value.email.trim() || '(no address)'}. Is this address right?`
        : `${who}${person.value?.username ? ` (@${person.value.username})` : ''} becomes a verified counsellor${as}. They're told straight away; your reason is not shown to them.`
})

// The few checks worth doing before asking (the server decides everything).
function check() {
    const found = {}
    if (mode.value === 'existing' && !person.value) found.userId = 'Choose the person.'
    if (!details.value.professionId) found.professionId = 'Choose their profession.'
    const reason = details.value.reason.trim()
    if (reason.length < props.reasonLimits.min) found.reason = `Give a reason of at least ${props.reasonLimits.min} characters.`

    errors.value = found

    return Object.keys(found).length === 0
}

function submit() {
    if (sending.value) return
    failure.value = ''
    if (!check()) return

    ask({
        title: mode.value === 'new' ? 'Check the email address' : 'Make them a verified counsellor?',
        message: summary.value,
        confirmLabel: mode.value === 'new' ? 'Yes, create and verify' : 'Yes, verify them',
        cancelLabel: 'Go back and edit',
        variant: 'primary',
    }, send)
}

// Field errors close the confirmation and show beside their fields; any other refusal stays in it.
async function send() {
    sending.value = true

    try {
        const res = await axios.post(route('admin.account_setup.counsellors.store'), {
            mode: mode.value,
            ...(mode.value === 'new' ? newPersonPayload(newPerson.value) : { userId: person.value?.id }),
            professionId: details.value.professionId,
            phone: details.value.phone.trim() || null,
            reason: details.value.reason.trim(),
        })
        emit('created', res.data.counsellor)
    } catch (err) {
        const fieldErrors = err.response?.data?.errors
        if (!fieldErrors) return err.response?.data?.message ?? 'Something went wrong. Please try again.'
        setErrorData(errors, fieldErrors, FIELDS)
    } finally {
        sending.value = false
    }
}
</script>

<template>
    <Modal :show="show" size="md" title="Add a counsellor" :closeable="!sending" padded @close="close">
        <form v-if="show" id="admin-add-counsellor-form" class="space-y-5" novalidate @submit.prevent="submit">
            <p class="text-sm text-gray-600">
                They become a verified counsellor straight away, for the usual verification period. No documents are needed.
            </p>

            <fieldset>
                <legend class="text-sm font-medium text-gray-700">Who</legend>
                <div class="mt-1 grid grid-cols-2 overflow-hidden rounded-md border border-gray-300">
                    <label v-for="(option, index) in MODES" :key="option.value" class="cursor-pointer">
                        <input v-model="mode" type="radio" class="peer sr-only" name="add-counsellor-mode" :value="option.value" :disabled="sending" />
                        <span
                            class="block px-3 py-2 text-center text-sm text-gray-700 peer-checked:bg-gray-800 peer-checked:font-semibold peer-checked:text-white peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-indigo-500"
                            :class="{ 'border-l border-gray-300': index > 0 }"
                        >{{ option.label }}</span>
                    </label>
                </div>
            </fieldset>

            <div v-if="mode === 'existing'">
                <InputLabel for="add_counsellor_person" value="Person" />
                <AdminPersonPicker id="add_counsellor_person" v-model="person" role="counsellor_candidate" class="mt-1" :disabled="sending" />
                <p class="mt-1 text-xs text-gray-500">Adults only. People who are already counsellors, administrators or suspended aren't listed.</p>
                <InputError class="mt-2" :message="errors.userId" />
                <p
                    v-if="person?.invite_pending"
                    class="mt-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
                    role="status"
                >They haven't accepted their invite yet, so they can't sign in until they set a password from it.</p>
            </div>

            <div v-else class="space-y-4">
                <p class="text-sm text-gray-600">For an adult (18 or over). We'll email them a link to choose their own password; {{ lifetime }}.</p>
                <AdminNewPersonFields v-model="newPerson" :errors="errors" id-prefix="add_counsellor" />
            </div>

            <div class="space-y-4 border-t border-gray-200 pt-5">
                <div>
                    <InputLabel for="add_counsellor_profession" value="Profession" />
                    <select
                        id="add_counsellor_profession"
                        v-model="details.professionId"
                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        required
                        :disabled="sending"
                    >
                        <option value="" disabled>Choose a profession</option>
                        <option v-for="profession in professions" :key="profession.id" :value="profession.id">{{ profession.name }}</option>
                    </select>
                    <InputError class="mt-2" :message="errors.professionId" />
                </div>

                <div>
                    <InputLabel for="add_counsellor_phone" value="Counsellor phone (optional)" />
                    <TextInput id="add_counsellor_phone" v-model="details.phone" type="tel" class="mt-1 block w-full" autocomplete="off" maxlength="13" />
                    <InputError class="mt-2" :message="errors.phone" />
                </div>

                <div>
                    <InputLabel for="add_counsellor_reason" value="Reason" />
                    <TextBox
                        id="add_counsellor_reason"
                        v-model="details.reason"
                        class="mt-1 block w-full"
                        rows="3"
                        :maxlength="reasonLimits.max"
                        required
                        aria-describedby="add_counsellor_reason_hint"
                    />
                    <p id="add_counsellor_reason_hint" class="mt-1 text-xs text-gray-500">Why you're verifying them, at least {{ reasonLimits.min }} characters. Only administrators see this.</p>
                    <InputError class="mt-2" :message="errors.reason" />
                </div>
            </div>

            <InputError :message="failure || errors.mode" />
        </form>

        <template #footer>
            <SecondaryButton :disabled="sending" @click="close">Cancel</SecondaryButton>
            <PrimaryButton form="admin-add-counsellor-form" :busy="sending">{{ mode === 'new' ? 'Create and verify' : 'Verify as counsellor' }}</PrimaryButton>
        </template>
    </Modal>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel">
        <p
            v-if="mode === 'existing' && person?.invite_pending"
            class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
        >Invite not yet accepted: they can't sign in until they set a password from it.</p>
    </ConfirmDialog>
</template>
