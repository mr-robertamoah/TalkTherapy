<script setup>
// SCRUM-36 (TT-5.1): the signed-in person's private journal. Only they can read it -- no counsellor, guardian,
// organisation or administrator -- and the page says so, beside the way to urgent help (nothing here is read, so
// nothing here can raise the alarm). SCRUM-38: export as a PDF, behind the same checks as "Download a copy".
import { computed, nextTick, onMounted, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Card from '@/Components/Card.vue'
import InputError from '@/Components/InputError.vue'
import InputLabel from '@/Components/InputLabel.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import MiniModal from '@/Components/MiniModal.vue'
import TextInput from '@/Components/TextInput.vue'
import ConfirmedPdfExport from '@/Components/ConfirmedPdfExport.vue'
import useHelpNow from '@/Composables/useHelpNow'
import useConfirm from '@/Composables/useConfirm'
import useFormat from '@/Composables/useFormat'
import { t, tChoice } from '@/Support/i18n'

const props = defineProps({
    limits: { type: Object, required: true },
    // SCRUM-38: what the export needs to ask for.
    exportGate: { type: Object, required: true },
})

const { show: showHelp } = useHelpNow()
const { formatDate, formatNumber } = useFormat()

// Fetched on every visit, never kept as a page prop (code review): going Back mustn't show entries deleted since.
// SCRUM-440 (the user's TODO): the journal as day notes -- one per day, its newest entry and how many -- in numbered
// pages, searchable. Search sends the term in the body (never the URL); the server reads only your own entries.
const days = ref([])
const pageInfo = ref({ page: 1, lastPage: 1, total: 0 })
const loaded = ref(false)
const loadingDays = ref(false)
const loadError = ref('')
const listHeading = ref(null)
const searchInput = ref('')
const searching = ref('') // the term the notes show results for
const resultStatus = ref('')

onMounted(() => loadDays(1))

// Only the latest request's answer is shown (code review): a save's reload can cross a search still on its way.
let latestRequest = 0

async function loadDays(page = pageInfo.value.page) {
    const request = ++latestRequest
    loadingDays.value = true
    loadError.value = ''
    try {
        const { data } = searching.value
            ? await axios.post(route('profile.journal.search'), { q: searching.value, page })
            : await axios.get(route('profile.journal.days'), { params: { page } })
        if (request !== latestRequest) return
        // A page emptied by a delete: straight to the last one there is (one request, not one a page).
        if (!data.data.length && page > data.lastPage) return loadDays(data.lastPage)
        days.value = data.data
        pageInfo.value = { page: data.page, lastPage: data.lastPage, total: data.total }
        loaded.value = true
        resultStatus.value = searching.value
            ? (data.total ? tChoice('journal.list.results', data.total, { count: data.total, term: searching.value }) : t('journal.list.no_results', { term: searching.value }))
            : ''
    } catch (err) {
        if (request !== latestRequest) return
        loadError.value = err.response?.status === 422 ? (err.response.data.errors?.q?.[0] ?? t('journal.list.search_invalid'))
            : err.response?.status === 429 ? t('journal.list.search_too_fast')
            : t('journal.list.load_failed')
    } finally {
        if (request === latestRequest) loadingDays.value = false
    }
}

// The pressed button may now be disabled (the first or last page): focus goes to the list's heading.
async function goToPage(page) {
    await loadDays(page)
    nextTick(() => listHeading.value?.focus())
}

function search() {
    searching.value = searchInput.value.trim()
    loadDays(1)
}

function clearSearch() {
    searchInput.value = ''
    searching.value = ''
    loadDays(1)
}

// --- one day, in a dialog ---
const openDay = ref(null) // the note
const dayEntries = ref([])
const dayCursor = ref(null)
const dayLoading = ref(false)
const dayError = ref('')
const dayHeading = ref(null)

async function showDay(note, more = false) {
    openDay.value = note
    dayLoading.value = true
    dayError.value = ''
    if (!more) {
        dayEntries.value = []
        dayCursor.value = null
    }
    try {
        const { data } = await axios.get(route('profile.journal.entries'), { params: { date: note.date, ...(more ? { cursor: dayCursor.value } : {}) } })
        dayEntries.value = [...dayEntries.value, ...data.data]
        dayCursor.value = data.nextCursor
    } catch {
        dayError.value = t('journal.day.load_failed')
    } finally {
        dayLoading.value = false
    }
}

function closeDay() {
    openDay.value = null
}

function matches(entry) {
    if (!searching.value) return false
    // As the server compares (not locale-dependent), so the highlight matches the results.
    const term = searching.value.toLowerCase()
    return `${entry.title ?? ''}\n${entry.content}`.toLowerCase().includes(term)
}

const today = () => {
    const now = new Date()
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
}

// The form: a new entry, or the one being edited.
const editing = ref(null)
const form = ref({ title: '', content: '', written_on: today() })
const errors = ref({})
const saving = ref(false)
const status = ref('')
const contentInput = ref(null)
const formHeading = ref(null)

const remaining = computed(() => props.limits.content - (form.value.content?.length ?? 0))

function startNew() {
    editing.value = null
    form.value = { title: '', content: '', written_on: today() }
    errors.value = {}
}

// SCRUM-525: the empty journal's next step -- the form above, ready to write in.
function writeFirst() {
    startNew()
    nextTick(() => {
        formHeading.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
        contentInput.value?.focus()
    })
}

function startEdit(entry) {
    closeDay()
    editing.value = entry.id
    form.value = { title: entry.title ?? '', content: entry.content, written_on: entry.writtenOn }
    errors.value = {}
    status.value = ''
    nextTick(() => {
        formHeading.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
        contentInput.value?.focus()
    })
}

function firstErrors(err) {
    return Object.fromEntries(Object.entries(err.response?.data?.errors ?? {}).map(([key, messages]) => [key, messages[0]]))
}

async function save() {
    saving.value = true
    errors.value = {}
    status.value = ''

    try {
        if (editing.value) {
            await axios.patch(route('profile.journal.update', editing.value), form.value)
            status.value = t('journal.form.saved')
        } else {
            await axios.post(route('profile.journal.store'), form.value)
            status.value = t('journal.form.added')
        }
        startNew()
        // Re-dated entries move between days: the notes are fetched again.
        loadDays()
        // The button that was pressed changed (QA): back to writing.
        nextTick(() => contentInput.value?.focus())
    } catch (err) {
        if (err.response?.status === 422) {
            errors.value = firstErrors(err)
        } else if (err.response?.status === 429) {
            errors.value = { form: t('journal.form.too_fast') }
        } else {
            errors.value = { form: t('journal.form.failed') }
        }
    } finally {
        saving.value = false
    }
}

// Deleting -- one entry, or all of them -- asks first, and says it can't be undone. SCRUM-538: on the shared
// confirmation; a failure keeps it open with the reason.
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

function askDelete(target) {
    const all = target === 'all'

    ask({
        title: all ? t('journal.delete.all_title') : t('journal.delete.one_title'),
        message: all ? t('journal.delete.all_message') : t('journal.delete.one_message'),
        confirmLabel: all ? t('journal.delete.all_confirm') : t('journal.delete.one_confirm'),
    }, () => deleteJournal(target))
}

async function deleteJournal(target) {
    try {
        if (target === 'all') {
            await axios.delete(route('profile.journal.destroy-all'))
            closeDay()
            status.value = t('journal.delete.all_done')
        } else {
            const id = target.id
            await axios.delete(route('profile.journal.destroy', id))
            dayEntries.value = dayEntries.value.filter((entry) => entry.id !== id)
            if (openDay.value) openDay.value = { ...openDay.value, entries: openDay.value.entries - 1 }
            if (!dayEntries.value.length) closeDay()
            status.value = t('journal.delete.one_done')
        }
    } catch {
        return t('journal.delete.failed')
    }

    if (editing.value && (target === 'all' || editing.value === target.id)) startNew()
    await loadDays()
    // The button that opened the dialog is gone with its entry: focus goes to the day still open, else the notes.
    nextTick(() => (openDay.value ? dayHeading.value : listHeading.value)?.focus())
}

// A calendar day, not an instant: never shifted by the viewer's time zone.
function day(value) {
    return formatDate(`${value}T00:00:00Z`, { weekday: 'short', year: 'numeric', month: 'long', day: 'numeric', timeZone: 'UTC' })
}

const entryCount = (n) => tChoice('journal.list.entries', n, { count: n })

// What a day's note is read out as.
function dayLabel(note) {
    return t('journal.list.open_day', { day: day(note.date), entries: entryCount(note.entries) })
        + (note.matches ? t('journal.list.open_day_matching', { matches: note.matches }) : '')
        + (note.latest?.title ? t('journal.list.open_day_latest', { title: note.latest.title }) : '')
}

const entryTitle = (entry) => (entry.title ? t('journal.day.label_title', { title: entry.title }) : '')
</script>

<template>
    <Head :title="t('journal.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ t('journal.title') }}</h2>
        </template>

        <div class="py-10">
            <div class="mx-auto w-full max-w-3xl px-4 space-y-6">
                <Card class="text-sm text-gray-700 space-y-2">
                    <p>
                        {{ t('journal.intro.private_before') }} <strong>{{ t('journal.intro.private_strong') }}</strong> {{ t('journal.intro.private_after') }}
                    </p>
                    <p>
                        {{ t('journal.intro.help_before') }} <button type="button" class="text-indigo-700 underline hover:text-indigo-900" @click="showHelp">{{ t('journal.intro.help_link') }}</button>
                        {{ t('journal.intro.help_after') }}
                    </p>
                    <p class="text-xs text-gray-500">
                        {{ t('journal.intro.data_before') }} <Link :href="route('profile.your-data')" class="underline">{{ t('journal.intro.data_link') }}</Link>
                        {{ t('journal.intro.data_after') }}
                    </p>
                </Card>

                <Card as="section" aria-labelledby="journal-form-title">
                    <h3 id="journal-form-title" ref="formHeading" class="text-lg font-semibold text-gray-900 scroll-mt-4">
                        {{ editing ? t('journal.form.edit') : t('journal.form.new') }}
                    </h3>
                    <form class="mt-4 space-y-4" @submit.prevent="save" @input="status = ''">
                        <div class="grid gap-4 sm:grid-cols-[1fr_auto]">
                            <div>
                                <InputLabel for="journal-title" :value="t('journal.form.title')" />
                                <TextInput id="journal-title" v-model="form.title" type="text" class="mt-1 block w-full" :maxlength="limits.title" />
                                <InputError role="alert" class="mt-2" :message="errors.title" />
                            </div>
                            <div>
                                <InputLabel for="journal-date" :value="t('journal.form.date')" />
                                <TextInput id="journal-date" v-model="form.written_on" type="date" class="mt-1 block w-full" :max="today()" required />
                                <InputError role="alert" class="mt-2" :message="errors.written_on" />
                            </div>
                        </div>
                        <div>
                            <InputLabel for="journal-content" :value="t('journal.form.content')" />
                            <textarea
                                id="journal-content"
                                ref="contentInput"
                                v-model="form.content"
                                rows="8"
                                :maxlength="limits.content"
                                required
                                aria-describedby="journal-content-count"
                                class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm"
                            ></textarea>
                            <p id="journal-content-count" class="mt-1 text-xs text-gray-500 text-end">{{ t('journal.form.left', { count: formatNumber(remaining) }) }}</p>
                            <InputError role="alert" class="mt-2" :message="errors.content" />
                        </div>
                        <InputError role="alert" :message="errors.form" />
                        <div class="flex flex-wrap items-center gap-3">
                            <PrimaryButton :busy="saving">{{ editing ? t('journal.form.save') : t('journal.form.add') }}</PrimaryButton>
                            <SecondaryButton v-if="editing" type="button" :disabled="saving" @click="startNew">{{ t('journal.form.cancel') }}</SecondaryButton>
                            <p role="status" class="text-sm text-green-800">{{ status }}</p>
                        </div>
                    </form>
                </Card>

                <section aria-labelledby="journal-list-title" class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h3 id="journal-list-title" ref="listHeading" tabindex="-1" class="text-lg font-semibold text-gray-900 focus:outline-none">{{ t('journal.list.title') }}</h3>
                        <ConfirmedPdfExport v-if="pageInfo.total || searching" id-prefix="journal-export" :gate="exportGate" />
                    </div>

                    <!-- SCRUM-440: search titles and text. -->
                    <form v-if="pageInfo.total || searching" role="search" class="flex flex-wrap items-end gap-2" @submit.prevent="search">
                        <div class="flex-1 min-w-[12rem]">
                            <InputLabel for="journal-search" :value="t('journal.list.search')" />
                            <TextInput id="journal-search" v-model="searchInput" type="search" class="mt-1 block w-full" minlength="2" maxlength="100" autocomplete="off" />
                        </div>
                        <PrimaryButton :disabled="loadingDays || searchInput.trim().length < 2">{{ t('journal.list.search_button') }}</PrimaryButton>
                        <SecondaryButton v-if="searching" type="button" @click="clearSearch">{{ t('journal.list.clear') }}</SecondaryButton>
                    </form>
                    <p class="text-sm text-gray-700" role="status">{{ loadingDays && !loaded ? t('journal.list.loading') : resultStatus }}</p>
                    <InputError role="alert" :message="loadError" />

                    <Card v-if="loaded && !pageInfo.total && !searching" class="text-sm text-gray-600 space-y-3">
                        <p>{{ t('journal.list.empty') }}</p>
                        <!-- SCRUM-525: the next step -- back to the form above. -->
                        <SecondaryButton type="button" @click="writeFirst">{{ t('journal.list.empty_action') }}</SecondaryButton>
                    </Card>

                    <!-- A note for each day: its newest entry, and how many. -->
                    <ul v-if="days.length" role="list" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <li v-for="note in days" :key="note.date">
                            <button
                                type="button"
                                class="flex h-full w-full flex-col rounded-lg border border-amber-200 bg-amber-50 p-4 text-left shadow-sm transition hover:border-amber-300 hover:shadow focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                :aria-label="dayLabel(note)"
                                @click="showDay(note)"
                            >
                                <span class="flex items-baseline justify-between gap-2">
                                    <span class="text-xs font-semibold uppercase tracking-wide text-amber-900">{{ day(note.date) }}</span>
                                    <span class="shrink-0 rounded-full bg-white px-2 py-0.5 text-xs font-medium text-amber-900 border border-amber-200">
                                        {{ note.matches ? t('journal.list.matching', { matches: note.matches, count: note.entries }) : entryCount(note.entries) }}
                                    </span>
                                </span>
                                <span v-if="note.latest?.title" class="mt-2 font-semibold text-gray-900 [overflow-wrap:anywhere]">{{ note.latest.title }}</span>
                                <span class="mt-1 text-sm text-gray-800 line-clamp-4 whitespace-pre-line [overflow-wrap:anywhere]">{{ note.latest?.preview }}</span>
                            </button>
                        </li>
                    </ul>

                    <!-- Pages of days. -->
                    <nav v-if="pageInfo.lastPage > 1" :aria-label="t('journal.list.pages')" class="flex items-center justify-between gap-3 text-sm">
                        <SecondaryButton type="button" :disabled="loadingDays || pageInfo.page <= 1" @click="goToPage(pageInfo.page - 1)">{{ t('journal.list.newer') }}</SecondaryButton>
                        <span>{{ t('journal.list.page', { page: pageInfo.page, last: pageInfo.lastPage }) }}</span>
                        <SecondaryButton type="button" :disabled="loadingDays || pageInfo.page >= pageInfo.lastPage" @click="goToPage(pageInfo.page + 1)">{{ t('journal.list.older') }}</SecondaryButton>
                    </nav>

                    <div v-if="pageInfo.total" class="pt-4 border-t border-gray-200">
                        <button type="button" class="text-sm text-red-700 underline hover:text-red-900" @click="askDelete('all')">{{ t('journal.list.delete_all') }}</button>
                    </div>
                </section>

                <!-- One day's entries, newest first. -->
                <MiniModal :show="!!openDay" size="lg" @close="closeDay">
                    <template #title>
                        <span ref="dayHeading" tabindex="-1" class="focus:outline-none">{{ openDay ? day(openDay.date) : '' }}</span>
                    </template>
                    <div v-if="openDay" class="text-sm text-gray-700">
                        <p class="text-xs text-gray-500" role="status">{{ dayLoading ? t('journal.day.loading') : entryCount(openDay.entries) }}</p>
                        <InputError role="alert" :message="dayError" />
                        <article
                            v-for="(entry, index) in dayEntries"
                            :key="entry.id"
                            class="mt-4 rounded-lg border p-4"
                            :class="matches(entry) ? 'border-indigo-300 bg-indigo-50' : 'border-gray-200 bg-white'"
                            :aria-labelledby="`journal-entry-${entry.id}`"
                        >
                            <h4 :id="`journal-entry-${entry.id}`" class="font-semibold text-gray-900 [overflow-wrap:anywhere]">
                                {{ entry.title || t('journal.day.untitled') }} <span v-if="matches(entry)" class="ms-1 text-xs font-normal text-indigo-800">{{ t('journal.day.matches') }}</span>
                            </h4>
                            <p class="mt-2 text-gray-800 whitespace-pre-line [overflow-wrap:anywhere]">{{ entry.content }}</p>
                            <div class="mt-3 flex gap-3">
                                <button type="button" class="min-h-[44px] px-2 text-indigo-700 underline hover:text-indigo-900" :aria-label="t('journal.day.edit_label', { number: index + 1 }) + entryTitle(entry)" @click="startEdit(entry)">{{ t('journal.day.edit') }}</button>
                                <button type="button" class="min-h-[44px] px-2 text-red-700 underline hover:text-red-900" :aria-label="t('journal.day.delete_label', { number: index + 1 }) + entryTitle(entry)" @click="askDelete(entry)">{{ t('journal.day.delete') }}</button>
                            </div>
                        </article>
                        <SecondaryButton v-if="dayCursor" type="button" class="mt-4" :disabled="dayLoading" @click="showDay(openDay, true)">{{ t('journal.day.more') }}</SecondaryButton>
                        <div class="mt-6 flex justify-end">
                            <SecondaryButton type="button" @click="closeDay">{{ t('journal.day.close') }}</SecondaryButton>
                        </div>
                    </div>
                </MiniModal>

                <!-- Asks before deleting: nothing deleted can be brought back. The shared dialog keeps focus inside it. -->
                <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />
            </div>
        </div>
    </AuthenticatedLayout>
</template>
