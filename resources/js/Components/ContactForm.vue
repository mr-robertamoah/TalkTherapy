<script setup>
import { computed, ref } from 'vue';
import axios from 'axios';
import { Link, usePage } from '@inertiajs/vue3';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextBox from '@/Components/TextBox.vue';
import TextInput from '@/Components/TextInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import useErrorHandler from '@/Composables/useErrorHandler';
import { t } from '@/Support/i18n';

// SCRUM-583 (SCRUM-560 M5): the one "Contact us" form -- in the dialog (ContactUsModal, both layouts) and on the /support
// page. Posts to support.messages.store, where the server decides who it is from: a signed-in person's own account (so
// their name and email are only shown here), or a guest's name and email. `website` is a honeypot, hidden from people.
// The types come from the server (shared prop contactTypes). `prefill` is the page's: a type, and what it is about -- only
// ever something the server has checked the person takes part in (and checks again on send); they can remove it.
const FIELDS = ['content', 'type', 'name', 'organisation', 'email']

const props = defineProps({
    // So the dialog and the page can both be on one page without two elements sharing an id.
    idPrefix: { type: String, default: 'contact' },
    prefill: { type: Object, default: () => ({}) },
})

const emits = defineEmits(['sent'])

const page = usePage()
const user = computed(() => page.props.auth?.user ?? null)
const types = computed(() => page.props.contactTypes ?? [])
const defaultType = () => (types.value.some((type) => type.value === props.prefill.topic) ? props.prefill.topic : 'GENERAL')

const { clearErrorData, setErrorData } = useErrorHandler()

const loading = ref(false)
const data = ref(emptyData())
const errors = ref(Object.fromEntries(FIELDS.map((field) => [field, ''])))
const formError = ref('')
const sent = ref(null)
const about = ref(prefilledAbout())
const aboutRemoved = ref(false)

const hint = computed(() => types.value.find((type) => type.value === data.value.type)?.hint ?? '')
const aboutLabel = computed(() => {
    const name = { name: about.value?.name ?? '' }

    return ({
        therapy: () => t('layout.contact.about_therapy', name),
        group: () => t('layout.contact.about_group', name),
        session: () => t('layout.contact.about_session', name),
    })[about.value?.kind]?.() ?? ''
})
const id = (field) => `${props.idPrefix}-${field}`

// What the page said the message is about (signed in only) -- again on "Send another message".
function prefilledAbout() {
    return user.value ? (props.prefill.about ?? null) : null
}

function emptyData() {
    return { content: '', type: defaultType(), name: '', organisation: '', email: '', website: '' }
}

function removeAbout() {
    about.value = null
    aboutRemoved.value = true
}

function payload() {
    const body = { ...data.value }
    if (user.value) {
        delete body.name
        delete body.email
        if (about.value) body[about.value.kind] = about.value.id
    }

    return body
}

async function send() {
    clearErrorData(errors, FIELDS)
    formError.value = ''
    loading.value = true

    try {
        const response = await axios.post(route('support.messages.store'), payload())
        sent.value = response.data?.contact ?? {}
        emits('sent', sent.value)
    } catch (err) {
        const status = err.response?.status

        if (status === 422 && err.response?.data?.errors) {
            setErrorData(errors, err.response.data.errors, FIELDS)
        } else if (status === 419) {
            // The page's session ended (its CSRF token expired): what they wrote stays in the form.
            formError.value = t('layout.contact.expired')
        } else if (status === 429) {
            formError.value = t('layout.contact.too_many')
        } else {
            formError.value = t('layout.contact.failed')
        }
    } finally {
        loading.value = false
    }
}

// Back to an empty form (the dialog calls this when it closes; "Send another message" too).
function reset() {
    data.value = emptyData()
    about.value = prefilledAbout()
    aboutRemoved.value = false
    clearErrorData(errors, FIELDS)
    formError.value = ''
    sent.value = null
}

defineExpose({ reset })
</script>

<template>
    <div v-if="sent" class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-900" role="status">
        <p class="font-semibold">{{ t('layout.contact.sent_title') }}</p>
        <p class="mt-1">{{ sent.reference ? t('layout.contact.sent_body', { reference: sent.reference }) : t('layout.contact.sent') }}</p>
        <SecondaryButton class="mt-4" @click="reset">{{ t('layout.contact.send_another') }}</SecondaryButton>
    </div>

    <form v-else class="relative space-y-4" novalidate @submit.prevent="send">
        <!-- SCRUM-580: a honeypot -- hidden from people and screen readers; a bot that fills it is answered as if sent. -->
        <div class="absolute -left-[10000px] top-auto w-px h-px overflow-hidden" aria-hidden="true">
            <input :id="id('website')" v-model="data.website" type="text" name="website" tabindex="-1" autocomplete="off" />
        </div>

        <div>
            <InputLabel :for="id('type')" :value="t('layout.contact.type')" />
            <select
                :id="id('type')"
                v-model="data.type"
                class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm"
                :aria-describedby="hint ? id('type-hint') : undefined"
                required
            >
                <option v-for="type in types" :key="type.value" :value="type.value">{{ type.label }}</option>
            </select>
            <p v-if="hint" :id="id('type-hint')" class="mt-1 text-xs text-gray-600">{{ hint }}</p>
            <InputError class="mt-2" :message="errors.type" />
        </div>

        <!-- What it is about: only ever the page's, already checked by the server; it can be removed. -->
        <div v-if="about" class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-gray-200 bg-gray-50 p-3 text-sm">
            <div class="min-w-0">
                <span class="font-semibold text-gray-900">{{ t('layout.contact.about_item') }}:</span>
                <span class="break-words text-gray-700"> {{ aboutLabel }}</span>
            </div>
            <button type="button" class="text-sm text-indigo-700 underline hover:text-indigo-900 rounded focus:outline-none focus:ring-2 focus:ring-indigo-500" @click="removeAbout">
                {{ t('layout.contact.about_remove') }}
            </button>
        </div>
        <p v-else-if="aboutRemoved" class="text-xs text-gray-600">{{ t('layout.contact.about_removed') }}</p>
        <p v-if="user && prefill.aboutAnonymous && !about" class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            {{ t('layout.contact.about_anonymous') }}
        </p>

        <template v-if="user">
            <div class="rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">
                <dl class="grid grid-cols-[auto,1fr] gap-x-3 gap-y-1">
                    <dt class="font-semibold text-gray-900">{{ t('layout.contact.name') }}</dt>
                    <dd class="break-words">{{ user.fullName || user.username }}</dd>
                    <dt class="font-semibold text-gray-900">{{ t('layout.contact.email') }}</dt>
                    <dd class="break-all">{{ user.email || t('layout.contact.account_no_email_short') }}</dd>
                </dl>
                <!-- SCRUM-590: a suspended account can't open its profile -- no link to it. -->
                <p v-if="$page.props.auth?.suspended" class="mt-2 text-xs text-gray-600">
                    {{ user.email ? t('layout.contact.account_note_suspended') : t('layout.contact.account_no_email_suspended') }}
                </p>
                <p v-else class="mt-2 text-xs text-gray-600">
                    {{ user.email ? t('layout.contact.account_note') : t('layout.contact.account_no_email') }}
                    <Link :href="route('profile.show')" class="text-indigo-700 underline hover:text-indigo-900">{{ t('layout.contact.account_profile') }}</Link>.
                </p>
            </div>
        </template>
        <template v-else>
            <div>
                <InputLabel :for="id('name')" :value="t('layout.contact.name')" />
                <TextInput :id="id('name')" v-model="data.name" class="mt-1 block w-full" autocomplete="name" required />
                <InputError class="mt-2" :message="errors.name" />
            </div>
            <div>
                <InputLabel :for="id('email')" :value="t('layout.contact.email')" />
                <TextInput :id="id('email')" v-model="data.email" type="email" class="mt-1 block w-full" autocomplete="email" required />
                <InputError class="mt-2" :message="errors.email" />
            </div>
        </template>

        <div>
            <InputLabel :for="id('organisation')" :value="t('layout.contact.organisation')" />
            <TextInput :id="id('organisation')" v-model="data.organisation" class="mt-1 block w-full" autocomplete="organization" />
            <InputError class="mt-2" :message="errors.organisation" />
        </div>

        <div>
            <InputLabel :for="id('content')" :value="t('layout.contact.content')" />
            <TextBox :id="id('content')" v-model="data.content" class="mt-1 block w-full" rows="6" :aria-describedby="id('content-hint')" required />
            <p :id="id('content-hint')" class="mt-1 text-xs text-gray-600">{{ t('layout.contact.content_hint') }}</p>
            <InputError class="mt-2" :message="errors.content" />
        </div>

        <p v-if="formError" class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800" role="alert">{{ formError }}</p>

        <div class="flex justify-end">
            <PrimaryButton :busy="loading">{{ t('layout.contact.send') }}</PrimaryButton>
        </div>
    </form>
</template>
