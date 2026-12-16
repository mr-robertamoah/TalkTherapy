<script setup>
// SCRUM-554: the admin area's tabs -- a real tablist (RequestModal.vue's pattern, SCRUM-512): role tablist/tab/tabpanel,
// aria-selected and aria-controls, one tab in the Tab order (roving tabindex), Arrow keys, Home and End move between
// tabs and select them. A solid segment control (no blur, no translucency); on a narrow screen the row scrolls
// sideways instead of wrapping. Each tab may carry a count badge.
//
//   <AdminTabs :tabs="[{ key: 'counsellors', label: 'Counsellor payouts' }, { key: 'accounts', label: 'Payout accounts', count: 3 }]"
//       :active="tab" label="Payout sections" @change="(key) => selectTab(key)">
//       <template #default="{ active }"> ...the active tab's content... </template>
//   </AdminTabs>
//
// It only shows and announces the tabs; what a change does (e.g. an Inertia visit with the tab in the URL --
// useAdminTabs) is the page's.
import { nextTick, onMounted, useId, watch } from 'vue'

const props = defineProps({
    // [{ key, label, count?, countLabel? }] -- count: a badge (omitted when null/undefined; 0 is shown); countLabel: what
    // a screen reader hears after it (e.g. "waiting for review").
    tabs: { type: Array, required: true },
    active: { type: String, required: true },
    // The tablist's accessible name.
    label: { type: String, default: 'Sections' },
})

const emit = defineEmits(['change'])

const uid = useId()
const tabId = (key) => `${uid}-tab-${key}`
const panelId = `${uid}-panel`
const tabRefs = []

function select(key) {
    if (key !== props.active) emit('change', key)
}

// On a narrow screen the row scrolls sideways: keep the selected tab in view (on load, e.g. ?tab=accounts, and on a
// change), scrolling only the row's own scroller, never the page.
function revealActive() {
    const tab = tabRefs[props.tabs.findIndex((item) => item.key === props.active)]
    const row = tab?.closest('[data-admin-tabs-scroller]')
    if (!tab || !row) return
    const tabBox = tab.getBoundingClientRect()
    const rowBox = row.getBoundingClientRect()
    if (tabBox.left < rowBox.left) row.scrollLeft -= rowBox.left - tabBox.left
    else if (tabBox.right > rowBox.right) row.scrollLeft += tabBox.right - rowBox.right
}

onMounted(revealActive)
watch(() => props.active, () => nextTick(revealActive))

function onKeydown(event, index) {
    const last = props.tabs.length - 1
    const next = { ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: last }[event.key]
    if (next === undefined) return
    event.preventDefault()
    const target = next > last ? 0 : (next < 0 ? last : next)
    select(props.tabs[target].key)
    nextTick(() => tabRefs[target]?.focus())
}
</script>

<template>
    <div>
        <div class="max-w-full overflow-x-auto" data-admin-tabs-scroller>
            <div role="tablist" :aria-label="label" class="inline-flex gap-1 rounded-lg bg-gray-100 p-1">
                <button
                    v-for="(tab, index) in tabs"
                    :key="tab.key"
                    :ref="(el) => { tabRefs[index] = el }"
                    :id="tabId(tab.key)"
                    type="button"
                    role="tab"
                    :aria-selected="active === tab.key ? 'true' : 'false'"
                    :aria-controls="panelId"
                    :tabindex="active === tab.key ? 0 : -1"
                    class="relative inline-flex shrink-0 items-center gap-2 whitespace-nowrap min-h-[44px] px-4 text-sm rounded-md transition duration-75 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                    :class="active === tab.key ? 'bg-gray-800 text-white' : 'text-gray-700 hover:bg-gray-200'"
                    @click="() => select(tab.key)"
                    @keydown="(event) => onKeydown(event, index)"
                >
                    <span>{{ tab.label }}</span>
                    <span
                        v-if="tab.count != null"
                        class="inline-flex min-w-[1.5rem] justify-center rounded-full px-1.5 text-xs font-medium"
                        :class="active === tab.key ? 'bg-white text-gray-900' : 'bg-gray-300 text-gray-800'"
                    >{{ tab.count }}<span v-if="tab.countLabel" class="sr-only"> {{ tab.countLabel }}</span></span>
                </button>
            </div>
        </div>

        <div :id="panelId" role="tabpanel" :aria-labelledby="tabId(active)" tabindex="0" class="mt-6 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 rounded-lg">
            <slot :active="active" />
        </div>
    </div>
</template>
