<script setup>
// SCRUM-393: one picker for a kind of item -- search first, then the matching items as toggle chips (a tick when
// chosen), "Load more" for the next page, the chosen ones listed underneath, and "Add a ..." when the search finds
// nothing that fits. Selection is the parent's (v-model, the item objects); this only fetches and shows.
// SCRUM-508: the one way cases, languages, religions, professions, topics and sessions are attached anywhere (the
// preferences page, the therapy, session and topic forms, the counsellor's profile dialogs). `kind` names the words
// and the lookup route (Support/preferencePicker.js); `lookupParams` adds route params (a therapy's topics need its
// id); `options` picks from a fixed list instead (a session's cases, from its therapy's). `max` null is no limit; a
// max of one swaps. "Add a ..." emits `add` (the search typed so far) -- the parent opens AddPreferenceItemModal and
// hands the new item back with added(item).
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import TextInput from './TextInput.vue'
import { t } from '@/Support/i18n'
import { PICKER_KINDS, filterOptions, isChosen, isFull, addChoice, addOutcome, readLookupPage, toggleChoice } from '@/Support/preferencePicker'

const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    kind: { type: String, required: true, validator: (value) => value in PICKER_KINDS },
    // Defaults to the kind's own lookup route.
    lookupRoute: { type: String, default: null },
    lookupParams: { type: Object, default: () => ({}) },
    // A fixed list to choose from (no lookup, searched here).
    options: { type: Array, default: null },
    max: { type: Number, default: null },
    canAdd: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'add'])

// Literal keys, so the key checks find them.
const WORDS = {
    cases: () => [t('ui.picker.kinds.cases.one'), t('ui.picker.kinds.cases.many')],
    languages: () => [t('ui.picker.kinds.languages.one'), t('ui.picker.kinds.languages.many')],
    religions: () => [t('ui.picker.kinds.religions.one'), t('ui.picker.kinds.religions.many')],
    professions: () => [t('ui.picker.kinds.professions.one'), t('ui.picker.kinds.professions.many')],
    topics: () => [t('ui.picker.kinds.topics.one'), t('ui.picker.kinds.topics.many')],
    sessions: () => [t('ui.picker.kinds.sessions.one'), t('ui.picker.kinds.sessions.many')],
}
const words = computed(() => {
    const [thing, things] = WORDS[props.kind]()

    return { thing, things }
})

const searchId = `picker-search-${useId()}`
const search = ref('')
const fetched = ref([])
const page = ref(1)
const hasMore = ref(false)
const loading = ref(false)
const failed = ref(false)
// One always-mounted polite live region (a region that appears with its text is often not read): loading, a load
// failure, what happened to a newly added item, and why a chip can't be chosen.
const announcement = ref('')
let timer = null
let latest = 0

const fixed = computed(() => Array.isArray(props.options))
const items = computed(() => fixed.value ? filterOptions(props.options, search.value) : fetched.value)
// A short fixed list needs no search box.
const showSearch = computed(() => !fixed.value || props.options.length > 8)
const full = computed(() => isFull(props.modelValue, props.max))
const chosen = (item) => isChosen(props.modelValue, item)
// A max of one swaps, so a chip is only ever off-limits when several may be chosen and there's no room.
const blocked = (item) => !chosen(item) && full.value && props.max !== 1

// Cleared first, so the same words said twice in a row are read again.
function announce(message) {
    announcement.value = ''
    if (message) nextTick(() => { announcement.value = message })
}

async function load(more = false) {
    if (fixed.value) return

    const ticket = ++latest
    loading.value = true
    failed.value = false
    announce(t('ui.picker.loading', { things: words.value.things }))
    const nextPage = more ? page.value + 1 : 1
    const lookup = props.lookupRoute ?? PICKER_KINDS[props.kind].lookupRoute

    await axios.get(route(lookup, { ...props.lookupParams, name: search.value.trim(), page: nextPage }))
        .then((res) => {
            if (ticket !== latest) return
            const lookupPage = readLookupPage(res.data)
            fetched.value = more ? [...fetched.value, ...lookupPage.items] : [...lookupPage.items]
            page.value = nextPage
            hasMore.value = lookupPage.hasMore
            announce('')
        })
        .catch(() => {
            if (ticket !== latest) return
            failed.value = true
            announce(t('ui.picker.load_failed', { things: words.value.things }))
        })
        .finally(() => { if (ticket === latest) loading.value = false })
}

watch(search, () => {
    if (fixed.value) return
    clearTimeout(timer)
    timer = setTimeout(() => load(), 300)
})

onMounted(() => load())
onBeforeUnmount(() => clearTimeout(timer))

function toggle(item) {
    // Blocked chips stay focusable (aria-disabled), so a tap says why instead of doing nothing.
    if (blocked(item)) {
        announce(t('ui.picker.blocked', { name: item.name }))
        return
    }
    emit('update:modelValue', toggleChoice(props.modelValue, item, props.max))
}

// A newly added item goes to the top of the list (and is chosen, when there's room).
function added(item) {
    if (!item) return
    fetched.value = [item, ...fetched.value.filter((existing) => existing.id !== item.id)]
    const next = addChoice(props.modelValue, item, props.max)
    const outcome = addOutcome(props.modelValue, next, item)
    if (next !== props.modelValue) emit('update:modelValue', next)
    if (outcome === 'chosen') announce(t('ui.picker.added_chosen', { name: item.name }))
    else if (outcome === 'full') announce(t('ui.picker.added_full', { name: item.name }))
}

defineExpose({ added })

const chip = 'inline-flex max-w-full items-center gap-1.5 min-h-[36px] rounded-full border px-3 py-1 text-left text-sm capitalize transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-1'
</script>

<template>
    <div class="min-w-0">
        <template v-if="showSearch">
            <label :for="searchId" class="sr-only">{{ t('ui.picker.search', { things: words.things }) }}</label>
            <TextInput
                :id="searchId"
                v-model="search"
                type="search"
                maxlength="100"
                class="block w-full max-w-[500px]"
                :placeholder="t('ui.picker.search', { things: words.things })"
            />
        </template>

        <div
            class="flex flex-wrap gap-2"
            :class="showSearch ? 'mt-3' : ''"
            role="group"
            :aria-label="t('ui.picker.choices', { things: words.things })"
            :aria-busy="loading"
        >
            <button
                v-for="item in items"
                :key="item.id"
                type="button"
                :class="[chip, chosen(item)
                    ? 'border-blue-600 bg-blue-600 text-white hover:bg-blue-700'
                    : 'border-gray-300 bg-white text-gray-800 hover:border-gray-400 hover:bg-gray-50',
                    blocked(item) ? 'cursor-not-allowed opacity-50' : '']"
                :aria-pressed="chosen(item)"
                :aria-disabled="blocked(item) ? 'true' : undefined"
                :title="item.description ?? item.about ?? ''"
                @click="toggle(item)"
            >
                <svg v-if="chosen(item)" class="h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-8 8a1 1 0 0 1-1.4 0l-4-4a1 1 0 1 1 1.4-1.4L8 12.6l7.3-7.3a1 1 0 0 1 1.4 0Z" clip-rule="evenodd" />
                </svg>
                <span class="min-w-0 break-words">{{ item.name }}</span>
            </button>

            <p v-if="!loading && !failed && !items.length" class="text-sm text-gray-600">
                {{ search.trim()
                    ? t('ui.picker.no_match', { things: words.things, search: search.trim() })
                    : t('ui.picker.none', { things: words.things }) }}
            </p>
        </div>

        <p class="sr-only" aria-live="polite" aria-atomic="true">{{ announcement }}</p>

        <p v-if="failed" class="mt-2 text-sm text-red-700">
            {{ t('ui.picker.load_failed', { things: words.things }) }}
            <button type="button" class="font-medium underline" @click="load()">{{ t('ui.picker.try_again') }}</button>
        </p>
        <p v-else-if="loading" class="mt-2 text-sm text-gray-600">{{ t('ui.picker.loading', { things: words.things }) }}</p>

        <div v-if="(hasMore && !loading) || canAdd" class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
            <button v-if="hasMore && !loading" type="button" class="font-medium text-blue-700 underline" @click="load(true)">
                {{ t('ui.picker.load_more', { things: words.things }) }}
            </button>
            <span v-if="canAdd" class="text-gray-600">
                {{ t('ui.picker.not_found') }}
                <button type="button" class="font-medium text-blue-700 underline" @click="emit('add', search.trim())">{{ t('ui.picker.add', { thing: words.thing }) }}</button>
            </span>
        </div>

        <div class="mt-5 border-t border-gray-100 pt-4">
            <div class="flex items-baseline justify-between gap-2">
                <h4 class="text-sm font-semibold text-gray-800">{{ t('ui.picker.chosen', { things: words.things }) }}</h4>
                <span class="shrink-0 text-xs text-gray-600">
                    {{ max == null
                        ? t('ui.picker.count_unlimited', { count: modelValue.length })
                        : t('ui.picker.count', { count: modelValue.length, max }) }}
                </span>
            </div>
            <p v-if="!modelValue.length" class="mt-2 text-sm text-gray-600">{{ t('ui.picker.none_chosen') }}</p>
            <ul v-else class="mt-2 flex flex-wrap gap-2">
                <li v-for="item in modelValue" :key="item.id" class="inline-flex max-w-full items-center gap-1 rounded-full border border-gray-200 bg-gray-100 py-0.5 pl-3 pr-0.5 text-sm capitalize text-gray-800">
                    <span class="min-w-0 break-words">{{ item.name }}</span>
                    <button
                        type="button"
                        class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-gray-600 hover:bg-gray-300 hover:text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                        :aria-label="t('ui.picker.remove', { name: item.name })"
                        @click="emit('update:modelValue', modelValue.filter((one) => one.id !== item.id))"
                    >
                        <svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path d="M5.3 5.3a1 1 0 0 1 1.4 0L10 8.6l3.3-3.3a1 1 0 1 1 1.4 1.4L11.4 10l3.3 3.3a1 1 0 0 1-1.4 1.4L10 11.4l-3.3 3.3a1 1 0 0 1-1.4-1.4L8.6 10 5.3 6.7a1 1 0 0 1 0-1.4Z" />
                        </svg>
                    </button>
                </li>
            </ul>
            <p v-if="max === 1" class="mt-2 text-xs text-gray-600">{{ t('ui.picker.one_only') }}</p>
            <p v-else-if="full" class="mt-2 text-xs text-gray-600">{{ t('ui.picker.full') }}</p>
        </div>
    </div>
</template>
