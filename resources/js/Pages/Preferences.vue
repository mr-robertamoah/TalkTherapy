<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Alert from '@/Components/Alert.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import useAlert from '@/Composables/useAlert';
import Checkbox from '@/Components/Checkbox.vue';
import StyledLink from '@/Components/StyledLink.vue';
import HelpButton from '@/Components/HelpButton.vue';
import PreferencePicker from '@/Components/PreferencePicker.vue';
import AddPreferenceItemModal from '@/Components/AddPreferenceItemModal.vue';
import PreferenceMatchMark from '@/Components/PreferenceMatchMark.vue';
import useGuidedTours from '@/Composables/useGuidedTours';
import { CHAT_ENTER } from '@/Support/chatComposer';
import { t } from '@/Support/i18n';

// SCRUM-113 (QA): the saved preferences arrive as plain lists (resources aren't wrapped, see
// HandleInertiaRequestsV2), so reading `.data` found nothing -- the page showed none saved, and saving
// wiped them. Either shape is read.
const asList = (value) => Array.isArray(value) ? value : (value?.data ?? [])

// SCRUM-393: each kind is one PreferencePicker (search first, choose, load more, add). Matches
// PreferenceRanking::MAX_PER_KIND, which the server enforces.
const MAX_PER_KIND = 20

const KINDS = {
    cases: {
        title: () => t('preferences.kinds.cases.title'),
        about: () => t('preferences.kinds.cases.about'),
    },
    languages: {
        title: () => t('preferences.kinds.languages.title'),
        about: () => t('preferences.kinds.languages.about'),
    },
    religions: {
        title: () => t('preferences.kinds.religions.title'),
        about: () => t('preferences.kinds.religions.about'),
    },
}

const { PAGES } = useGuidedTours()
const page = usePage()
const { alertData, clearAlertData, setAlertData } = useAlert()

const form = useForm({
    selectedCases: [],
    selectedLanguages: [],
    selectedReligions: [],
    anonymous: false,
    chatEnter: CHAT_ENTER.SEND,
})

// What's saved, from the page props (which a save refreshes).
const saved = computed(() => ({
    anonymous: page.props.auth?.user?.settings?.anonymous === true,
    // SCRUM-516 follow-up: what Enter does in the chat box ('send' when never chosen, see PreferenceService).
    chatEnter: page.props.chatEnter === CHAT_ENTER.NEWLINE ? CHAT_ENTER.NEWLINE : CHAT_ENTER.SEND,
    cases: asList(page.props.cases),
    languages: asList(page.props.languages),
    religions: asList(page.props.religions),
}))

const anonymous = ref(saved.value.anonymous)
const chatEnter = ref(saved.value.chatEnter)
const chatEnterOptions = computed(() => [
    { value: CHAT_ENTER.SEND, label: t('profile.chat_preferences.send') },
    { value: CHAT_ENTER.NEWLINE, label: t('profile.chat_preferences.newline'), help: t('profile.chat_preferences.newline_help') },
])
const selected = ref({
    cases: [...saved.value.cases],
    languages: [...saved.value.languages],
    religions: [...saved.value.religions],
})

const sameIds = (a, b) => a.length === b.length && a.every((item) => b.some((other) => other.id === item.id))
const changed = computed(() => anonymous.value !== saved.value.anonymous
    || chatEnter.value !== saved.value.chatEnter
    || Object.keys(KINDS).some((kind) => !sameIds(selected.value[kind], saved.value[kind])))

function submitPreferences() {
    form.anonymous = anonymous.value
    form.chatEnter = chatEnter.value
    form.selectedCases = selected.value.cases.map((c) => c.id)
    form.selectedLanguages = selected.value.languages.map((l) => l.id)
    form.selectedReligions = selected.value.religions.map((r) => r.id)

    form.post(route('preferences.set'), {
        preserveScroll: true,
        onSuccess: () => {
            // Take what the server saved as the new starting point.
            anonymous.value = saved.value.anonymous
            chatEnter.value = saved.value.chatEnter
            selected.value = { cases: [...saved.value.cases], languages: [...saved.value.languages], religions: [...saved.value.religions] }
            setAlertData({ message: t('preferences.saved'), type: 'success', show: true })
        },
        onError: () => setAlertData({ message: t('preferences.save_failed'), type: 'failed', show: true }),
    })
}

// Adding a case, language or religion that isn't listed (SCRUM-508: the shared AddPreferenceItemModal).
// Function refs: a ref object inside v-for would be filled with an array.
const pickers = {}
// The kind stays put on close, so the dialog's title doesn't change while it fades out.
const adding = ref({ open: false, kind: 'cases', name: '' })

function startAdding(kind, name) {
    adding.value = { open: true, kind, name }
}

function closeAdding() {
    adding.value.open = false
}

function addedNew(item) {
    pickers[adding.value.kind]?.added(item)
    closeAdding()
}

const card = 'bg-white overflow-hidden border border-gray-100 shadow-sm sm:rounded-lg p-6 text-gray-900'
</script>

<template>
    <Head :title="t('preferences.title')" />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ t('preferences.title') }}</h2>
        </template>

        <div class="py-12">
            <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                <div class="flex justify-end">
                    <HelpButton
                        :title="t('preferences.help')"
                        :page="PAGES.preference"
                        :user="$page.props.auth?.user"
                    />
                </div>

                <!-- SCRUM-415: they opened a link before signing up -- take them back to it. -->
                <div v-if="page.props.continueUrl" class="bg-white rounded-lg shadow-sm border border-blue-200 p-4 sm:p-5 flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-gray-700">{{ t('preferences.invitation') }}</p>
                    <a
                        :href="page.props.continueUrl"
                        class="inline-flex items-center px-4 py-2 bg-blue-600 rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2"
                    >{{ t('preferences.invitation_continue') }}</a>
                </div>

                <div :class="card">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-medium text-gray-900">{{ t('preferences.heading') }}</h3>
                            <p class="mt-1 text-sm text-gray-600">{{ t('preferences.intro') }}</p>
                        </div>
                        <StyledLink :href="route('profile.show')" :title="t('preferences.profile_link_title')" :text="t('preferences.profile_link')" class="shrink-0" />
                    </div>
                    <div class="mt-4 flex items-start gap-3 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-900">
                        <PreferenceMatchMark legend class="mt-0.5" />
                        <p>{{ t('preferences.match') }}</p>
                    </div>
                </div>

                <div id="preference-anon-id" class="relative"></div>
                <section :class="card" aria-labelledby="preference-anonymity">
                    <h3 id="preference-anonymity" class="text-lg font-medium text-gray-900">{{ t('preferences.anonymity.title') }}</h3>
                    <p class="mt-1 text-sm text-gray-600">{{ t('preferences.anonymity.about') }}</p>
                    <label class="mt-4 flex items-center">
                        <Checkbox name="anonymous" v-model:checked="anonymous" />
                        <span class="ms-2 text-sm text-gray-700">{{ t('preferences.anonymity.label') }}</span>
                    </label>
                </section>

                <div id="preference-chat-id" class="relative"></div>
                <section :class="card" aria-labelledby="preference-chat">
                    <h3 id="preference-chat" class="text-lg font-medium text-gray-900">{{ t('profile.chat_preferences.title') }}</h3>
                    <p class="mt-1 text-sm text-gray-600">{{ t('profile.chat_preferences.about') }}</p>
                    <fieldset class="mt-4">
                        <legend class="sr-only">{{ t('profile.chat_preferences.legend') }}</legend>
                        <div class="space-y-2">
                            <label
                                v-for="option in chatEnterOptions"
                                :key="option.value"
                                class="flex min-h-[44px] cursor-pointer items-start gap-3 rounded-md border p-3"
                                :class="chatEnter === option.value ? 'border-blue-600 bg-blue-50' : 'border-gray-200 bg-white hover:bg-gray-50'"
                            >
                                <input
                                    v-model="chatEnter"
                                    type="radio"
                                    name="chatEnter"
                                    :value="option.value"
                                    class="mt-0.5 h-4 w-4 border-gray-300 text-blue-600 focus:ring-blue-500"
                                />
                                <span class="text-sm">
                                    <span class="block text-gray-900">{{ option.label }}</span>
                                    <span v-if="option.help" class="block text-gray-600">{{ option.help }}</span>
                                </span>
                            </label>
                        </div>
                    </fieldset>
                </section>

                <template v-for="(kind, key) in KINDS" :key="key">
                    <div :id="`preference-${key}-id`" class="relative"></div>
                    <section :class="card" :aria-labelledby="`preference-${key}`">
                        <h3 :id="`preference-${key}`" class="text-lg font-medium text-gray-900">{{ kind.title() }}</h3>
                        <p class="mt-1 mb-4 text-sm text-gray-600">{{ kind.about() }}</p>
                        <PreferencePicker
                            :ref="(el) => { pickers[key] = el }"
                            v-model="selected[key]"
                            :kind="key"
                            :max="MAX_PER_KIND"
                            can-add
                            @add="(name) => startAdding(key, name)"
                        />
                    </section>
                </template>

                <div id="preference-action-id" class="relative"></div>
                <div class="sticky bottom-0 z-10 flex flex-wrap items-center justify-end gap-3 border border-gray-100 bg-white p-4 shadow-sm sm:rounded-lg">
                    <span v-if="changed" class="text-sm text-gray-600">{{ t('preferences.unsaved') }}</span>
                    <PrimaryButton
                        :busy="form.processing"
                        :disabled="!changed"
                        @click="submitPreferences"
                    >
                        {{ t('preferences.save') }}
                    </PrimaryButton>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>

    <AddPreferenceItemModal
        :show="adding.open"
        :kind="adding.kind"
        :initial-name="adding.name"
        @close="closeAdding"
        @added="addedNew"
    />
</template>
