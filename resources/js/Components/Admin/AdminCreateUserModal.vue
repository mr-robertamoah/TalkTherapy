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
import InputLabel from '@/Components/InputLabel.vue'
import InputError from '@/Components/InputError.vue'
import TextInput from '@/Components/TextInput.vue'
import CountrySelect from '@/Components/CountrySelect.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import useErrorHandler from '@/Composables/useErrorHandler'
import useConfirm from '@/Composables/useConfirm'

const props = defineProps({
    show: { type: Boolean, default: false },
    // How long the invite works, in whole days (the server's setting; 0: under a day).
    inviteDays: { type: Number, default: 0 },
})

const emit = defineEmits(['close', 'created'])
const { setErrorData } = useErrorHandler()
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const FIELDS = ['firstName', 'lastName', 'email', 'username', 'dob', 'country']
const blank = () => ({ firstName: '', lastName: '', email: '', username: '', dob: '', country: '' })

const form = ref(blank())
const errors = ref({})
const failure = ref('')
const sending = ref(false)

// The latest date of birth an adult can have (today, 18 years ago) -- the date picker's limit; the server decides.
const latestDob = computed(() => {
    const today = new Date()
    const limit = new Date(today.getFullYear() - 18, today.getMonth(), today.getDate())

    return `${limit.getFullYear()}-${String(limit.getMonth() + 1).padStart(2, '0')}-${String(limit.getDate()).padStart(2, '0')}`
})

watch(() => props.show, (open) => {
    if (!open) return
    form.value = blank()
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
        const res = await axios.post(route('admin.account_setup.users.store'), {
            ...form.value,
            username: form.value.username.trim() || null,
            country: form.value.country || null,
        })
        emit('created', res.data.user)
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
    <Modal :show="show" size="md" title="Create a user" :closeable="!sending" padded @close="close">
        <form v-if="show" id="admin-create-user-form" class="space-y-4" novalidate @submit.prevent="submit">
            <p class="text-sm text-gray-600">
                For an adult (18 or over). We'll email them a link to choose their own password; {{ lifetime }}.
            </p>

            <div>
                <InputLabel for="create_user_first_name" value="First name" />
                <TextInput id="create_user_first_name" v-model="form.firstName" type="text" class="mt-1 block w-full" autocomplete="off" maxlength="255" required />
                <InputError class="mt-2" :message="errors.firstName" />
            </div>

            <div>
                <InputLabel for="create_user_last_name" value="Last name" />
                <TextInput id="create_user_last_name" v-model="form.lastName" type="text" class="mt-1 block w-full" autocomplete="off" maxlength="255" required />
                <InputError class="mt-2" :message="errors.lastName" />
            </div>

            <div>
                <InputLabel for="create_user_email" value="Email" />
                <TextInput id="create_user_email" v-model="form.email" type="email" class="mt-1 block w-full" autocomplete="off" maxlength="255" required aria-describedby="create_user_email_hint" />
                <p id="create_user_email_hint" class="mt-1 text-xs text-gray-500">The invite goes here -- check it carefully.</p>
                <InputError class="mt-2" :message="errors.email" />
            </div>

            <div>
                <InputLabel for="create_user_dob" value="Date of birth" />
                <TextInput id="create_user_dob" v-model="form.dob" type="date" class="mt-1 block w-full" :max="latestDob" required />
                <InputError class="mt-2" :message="errors.dob" />
            </div>

            <div>
                <InputLabel for="create_user_username" value="Username (optional)" />
                <TextInput id="create_user_username" v-model="form.username" type="text" class="mt-1 block w-full" autocomplete="off" maxlength="255" aria-describedby="create_user_username_hint" />
                <p id="create_user_username_hint" class="mt-1 text-xs text-gray-500">Letters, numbers, - and _. Leave it empty and we'll make one from their name.</p>
                <InputError class="mt-2" :message="errors.username" />
            </div>

            <div>
                <InputLabel for="create_user_country" value="Country (optional)" />
                <CountrySelect v-model="form.country" input-id="create_user_country" class="mt-1 block w-full" />
                <InputError class="mt-2" :message="errors.country" />
            </div>

            <InputError :message="failure" />
        </form>

        <template #footer>
            <SecondaryButton :disabled="sending" @click="close">Cancel</SecondaryButton>
            <PrimaryButton form="admin-create-user-form" :busy="sending">Create and send invite</PrimaryButton>
        </template>
    </Modal>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />
</template>
