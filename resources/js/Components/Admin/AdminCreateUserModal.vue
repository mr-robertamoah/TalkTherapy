<script setup>
// SCRUM-574 (SCRUM-573 M1): a super administrator creating an adult's account -- one column, one main button. The
// account has no password: they're emailed an invite to set their own (which also confirms their email), so the
// administrator never sees or chooses a password. A child's account is made only when linking a guardian.
// Security review: a mistyped address would send someone else the way into this account, so the address is read back
// in a confirmation (ConfirmDialog) before anything is created.
import { computed, ref, watch } from 'vue'
import Modal from '@/Components/Modal.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import InputError from '@/Components/InputError.vue'
import AdminNewPersonFields from '@/Components/Admin/AdminNewPersonFields.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import useErrorHandler from '@/Composables/useErrorHandler'
import useConfirm from '@/Composables/useConfirm'
import { NEW_PERSON_FIELDS, blankNewPerson, newPersonPayload } from '@/Support/adminNewPerson'

const props = defineProps({
    show: { type: Boolean, default: false },
    // How long the invite works, in whole days (the server's setting; 0: under a day).
    inviteDays: { type: Number, default: 0 },
})

const emit = defineEmits(['close', 'created'])
const { setErrorData } = useErrorHandler()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const form = ref(blankNewPerson())
const errors = ref({})
const failure = ref('')
const sending = ref(false)

watch(() => props.show, (open) => {
    if (!open) return
    form.value = blankNewPerson()
    errors.value = {}
    failure.value = ''
})

function close() {
    if (!sending.value) emit('close')
}

const lifetime = computed(() => (props.inviteDays === 1 ? 'it works for 1 day' : (props.inviteDays > 1 ? `it works for ${props.inviteDays} days` : 'it works for a limited time')))

// Reads the address (and name) back first; only "yes" creates the account.
function submit() {
    if (sending.value) return
    errors.value = {}
    failure.value = ''
    const name = `${form.value.firstName} ${form.value.lastName}`.trim()

    ask({
        title: 'Check the email address',
        message: `An invite will be sent to ${form.value.email.trim() || '(no address)'}${name ? ` for ${name}` : ''}. Is this address right?`,
        confirmLabel: 'Yes, create and send',
        cancelLabel: 'Go back and edit',
        variant: 'primary',
    }, send)
}

// Field errors close the confirmation and show beside their fields; any other refusal stays in it.
async function send() {
    sending.value = true

    try {
        const res = await axios.post(route('admin.account_setup.users.store'), newPersonPayload(form.value))
        emit('created', res.data.user)
    } catch (err) {
        const fieldErrors = err.response?.data?.errors
        if (!fieldErrors) return err.response?.data?.message ?? 'Something went wrong. Please try again.'
        setErrorData(errors, fieldErrors, NEW_PERSON_FIELDS)
    } finally {
        sending.value = false
    }
}
</script>

<template>
    <Modal :show="show" size="md" title="Create a user" :closeable="!sending" padded @close="close">
        <form v-if="show" id="admin-create-user-form" class="space-y-4" novalidate @submit.prevent="submit">
            <p class="text-sm text-gray-600">
                For an adult (18 or over). We'll email them a link to choose their own password; {{ lifetime }}.
            </p>

            <AdminNewPersonFields v-model="form" :errors="errors" id-prefix="create_user" />

            <InputError :message="failure" />
        </form>

        <template #footer>
            <SecondaryButton :disabled="sending" @click="close">Cancel</SecondaryButton>
            <PrimaryButton form="admin-create-user-form" :busy="sending">Create and send invite</PrimaryButton>
        </template>
    </Modal>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />
</template>
