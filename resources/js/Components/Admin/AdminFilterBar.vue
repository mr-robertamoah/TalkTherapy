<script setup>
// SCRUM-554: the one filter bar for every admin list -- whichever of these the list takes, applied at once with an
// Inertia visit (useAdminListFilters: the filters and page in the URL, the list back on its page 1, and only the list's
// own prop reloaded):
//   list.options  -> one group per option the server allows (AdminListFilters::toProp(): { status: [{ value, label }] }),
//                    as pills (aria-pressed, "All" first) or, with options-as="select", a select. SCRUM-555: an option
//                    with a default (list.defaults) has no "All": its default is shown chosen when the URL has none
//   name-label    -> a name box (2 to 100 characters; AdminSearchBox's pause) -- only for a list with no search over
//                    the same names (the search IS the name filter there)
//   dates         -> from / to days, in UTC (date-label names them: "Made from", "Made to")
//   search-label  -> the list's own search (AdminSearchBox)
// and "Clear filters" while any of them is set. `list` is the list's prop ({ data, meta, filters, options }), `prop` its
// name (the partial reload; `also` names any other prop to reload with it), `prefix` its name in the URL when a page has
// several.
//
//   <AdminFilterBar prefix="history" prop="payoutHistory" :list="payoutHistory" dates date-label="Made"
//       search-label="Search by reference" label="Payout history filters" />
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue'
import AdminSearchBox from '@/Components/Admin/AdminSearchBox.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { currentOption, hasListFilters, isSendableDate, optionChoices, optionValue } from '@/Support/adminListFilters'

const props = defineProps({
    list: { type: Object, required: true },
    prop: { type: String, required: true },
    // SCRUM-555: other props a change reloads with the list (e.g. `searchTooMany`, or rows sent beside it).
    also: { type: Array, default: () => [] },
    prefix: { type: String, default: '' },
    // The group's accessible name, e.g. "Payout history filters".
    label: { type: String, default: 'Filters' },
    optionsAs: { type: String, default: 'pills', validator: (value) => ['pills', 'select'].includes(value) },
    // Each option group's heading, by option name (default: the name, capitalised -- "Status").
    optionLabels: { type: Object, default: () => ({}) },
    nameLabel: { type: String, default: '' },
    dates: { type: Boolean, default: false },
    dateLabel: { type: String, default: 'Date' },
    searchLabel: { type: String, default: '' },
    // SCRUM-555: the search's "more than 200 matches" note (AdminSearch::withoutInvolved(): a list that hides the rows
    // the viewer is involved in from a search reads at most that many).
    searchTooMany: { type: Boolean, default: false },
})

const visits = useAdminListFilters(props.prefix, { only: [props.prop, ...props.also] })
const uid = useId()

const filters = computed(() => props.list?.filters ?? {})
const defaults = computed(() => props.list?.defaults ?? {})
const optionGroups = computed(() => Object.entries(props.list?.options ?? {})
    .filter(([, choices]) => Array.isArray(choices) && choices.length)
    .map(([name, choices]) => ({
        name,
        id: `${uid}-${name}`,
        heading: props.optionLabels[name] ?? name.charAt(0).toUpperCase() + name.slice(1),
        choices: optionChoices(choices, defaults.value?.[name]),
    })))

// The filters this bar shows -- "Clear filters" clears only these (a page-wide search, say, is left alone).
const shown = computed(() => [
    ...optionGroups.value.map((group) => group.name),
    ...(props.nameLabel ? ['name'] : []),
    ...(props.dates ? ['from', 'to'] : []),
    ...(props.searchLabel ? ['search'] : []),
])
const filtered = computed(() => hasListFilters(filters.value, shown.value))

const current = (name) => filters.value?.[name] ?? ''
const currentChoice = (name) => currentOption(filters.value, defaults.value, name)

const choose = (name, value) => visits.apply({ [name]: optionValue(value, defaults.value?.[name]) })

// Typed text replaces the history entry rather than adding one per pause.
const typed = (name, term) => visits.apply({ [name]: term }, { replace: true })

// A date input reports each partial year while one is typed (0002, 0020, 0202, 2026): only a whole day the server
// reads, or nothing, is sent, after a short pause. What was typed is kept until the page echoes something else back.
const ids = { from: `${uid}-from`, to: `${uid}-to` }
const days = { from: ref(current('from')), to: ref(current('to')) }
const sent = { from: current('from'), to: current('to') }
let dayTimer = null

for (const name of ['from', 'to']) {
    watch(() => filters.value?.[name] ?? '', (value) => {
        if (value === sent[name]) return
        sent[name] = value
        days[name].value = value
    })
}

// Both days are sent together after the pause, those that changed and can be sent.
function dayChanged() {
    clearTimeout(dayTimer)
    dayTimer = setTimeout(() => {
        const changes = {}
        for (const name of ['from', 'to']) {
            const value = days[name].value ?? ''
            if (value !== sent[name] && isSendableDate(value)) changes[name] = value
        }
        if (!Object.keys(changes).length) return
        Object.assign(sent, changes)
        visits.apply(changes, { replace: true })
    }, 400)
}

const nameBox = ref(null)
const searchBox = ref(null)

// Everything typed or picked but not yet sent is dropped first, so none of it is applied after the clear.
function clearAll() {
    clearTimeout(dayTimer)
    for (const name of ['from', 'to']) {
        days[name].value = ''
        sent[name] = ''
    }
    nameBox.value?.reset()
    searchBox.value?.reset()
    visits.clear(shown.value)
}

onBeforeUnmount(() => clearTimeout(dayTimer))

const INPUT = 'block w-full min-h-[44px] rounded-md border-gray-300 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500'
</script>

<template>
    <div role="group" :aria-label="label" class="flex flex-col gap-4 lg:flex-row lg:flex-wrap lg:items-end">
        <template v-for="group in optionGroups" :key="group.name">
            <fieldset v-if="optionsAs === 'pills'">
                <legend class="block text-sm font-medium text-gray-700">{{ group.heading }}</legend>
                <div class="mt-1 flex flex-wrap gap-2">
                    <button
                        v-for="choice in group.choices"
                        :key="choice.value"
                        type="button"
                        class="min-h-[44px] px-3 text-sm rounded-md border transition duration-75 focus:outline-none focus:ring-2 focus:ring-gray-500 focus:ring-offset-1"
                        :class="currentChoice(group.name) === choice.value
                            ? 'bg-gray-800 text-white border-gray-800'
                            : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50'"
                        :aria-pressed="currentChoice(group.name) === choice.value ? 'true' : 'false'"
                        @click="() => choose(group.name, choice.value)"
                    >{{ choice.label }}</button>
                </div>
            </fieldset>

            <div v-else class="w-full sm:w-56">
                <label :for="group.id" class="block text-sm font-medium text-gray-700">{{ group.heading }}</label>
                <select :id="group.id" :class="['mt-1', INPUT]" :value="currentChoice(group.name)" @change="(event) => choose(group.name, event.target.value)">
                    <option v-for="choice in group.choices" :key="choice.value" :value="choice.value">{{ choice.label }}</option>
                </select>
            </div>
        </template>

        <AdminSearchBox v-if="nameLabel" ref="nameBox" :model-value="current('name')" :label="nameLabel" @search="(term) => typed('name', term)" />

        <AdminSearchBox v-if="searchLabel" ref="searchBox" :model-value="current('search')" :label="searchLabel" :too-many="searchTooMany" @search="(term) => typed('search', term)" />

        <div v-if="dates" class="sm:w-80">
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label :for="ids.from" class="block text-sm font-medium text-gray-700">{{ dateLabel }} from</label>
                    <input :id="ids.from" v-model="days.from.value" type="date" :max="days.to.value || undefined" :class="['mt-1', INPUT]" @input="dayChanged" @change="dayChanged" />
                </div>
                <div>
                    <label :for="ids.to" class="block text-sm font-medium text-gray-700">{{ dateLabel }} to</label>
                    <input :id="ids.to" v-model="days.to.value" type="date" :min="days.from.value || undefined" :class="['mt-1', INPUT]" @input="dayChanged" @change="dayChanged" />
                </div>
            </div>
            <p class="mt-1 text-xs text-gray-500">Days in UTC/GMT, as the list's dates are shown.</p>
        </div>

        <div v-if="filtered">
            <button
                type="button"
                class="min-h-[44px] rounded-md border border-gray-300 bg-white px-3 text-sm text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-gray-500 focus:ring-offset-1"
                @click="clearAll"
            >Clear filters</button>
        </div>
    </div>
</template>
