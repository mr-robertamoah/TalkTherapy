<script setup>
// SCRUM-514: the always-visible bar for a therapy's active session (or a counsellor's active discussion) -- under the
// therapy's title and at the top of its chat. A white card with a coloured left edge: where the session is in its
// time ("Starts in 12 min", "Live · 18 min left", "Running 5 min over", "Not started · ended 5 min ago"), its name, who
// else is online, one main action and a "⋯" menu for the rest. It holds no session state of its own: the page passes
// the session, its main action and menu (Support/sessionStatus.js sessionBarLayout) and answers the `action` event
// with its own handlers.
//
// Phase and minutes come from Support/sessionStatus.js, the time words from Support/format.js (formatDuration), against
// the page's one wall clock (Composables/useNow.js) -- the same one the page's action gates read.
//
// On a phone it sticks to the top of the screen while the session is running (live or over its time) -- only when
// `sticky`, and only as a direct child of a tall container (the page's own content), which is where the pages put it.
//
// Not a <Card> (review N9): the bar needs a coloured left edge and tighter padding at 390px, and Card's own border and
// padding classes can't reliably be overridden through `class` (which utility wins depends on Tailwind's stylesheet
// order -- the frontend-design skill's StyledLink gotcha). Same look otherwise: white, gray-200 border, shadow-sm.
import { computed, nextTick, onBeforeUnmount, onBeforeUpdate, ref, useId, watch } from 'vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import { t, tChoice } from '@/Support/i18n'
import useFormat from '@/Composables/useFormat'
import useNow from '@/Composables/useNow'
import { isRunning, othersOnline, sessionPhase } from '@/Support/sessionStatus'

const props = defineProps({
    // session | discussion -- only the words change.
    kind: {
        type: String,
        default: 'session',
        validator: (value) => ['session', 'discussion'].includes(value),
    },
    // The session or discussion: { name, status, startTime, endTime }.
    item: {
        type: Object,
        required: true,
    },
    // Who is on the therapy's presence channel ({ id, name, isMe }), as useTherapyState's onlineParticipants. null:
    // no presence line (a discussion's bar).
    participants: {
        type: Array,
        default: null,
    },
    // A group: avatars and a count. Otherwise "Dr Sarah is online".
    group: {
        type: Boolean,
        default: false,
    },
    // The main action, { key, label } (null: none); clicking it emits `action` with its key.
    primary: {
        type: Object,
        default: null,
    },
    // An action is running: the main button shows busy and the menu's items do nothing.
    primaryBusy: {
        type: Boolean,
        default: false,
    },
    // The "⋯" menu: [{ key, label, danger? }]; choosing one emits `action` with its key. Empty: no menu. With a
    // `details` one, the session's name is a button for it too.
    actions: {
        type: Array,
        default: () => [],
    },
    // What the page is doing for this session ("starting session"), read out politely.
    feedback: {
        type: String,
        default: '',
    },
    sticky: {
        type: Boolean,
        default: true,
    },
})

const emit = defineEmits(['action'])

const { formatDuration } = useFormat()
const now = useNow()

const phase = computed(() => sessionPhase(props.item ?? {}, now.value))
const running = computed(() => isRunning(phase.value.phase))

const pillText = computed(() => {
    const time = formatDuration(phase.value.minutes)

    return {
        upcoming: t('therapy.status_bar.starts_in', { time }),
        ready: t('therapy.status_bar.ready', { time }),
        live: t('therapy.status_bar.live', { time }),
        over: t('therapy.status_bar.over', { time }),
        missed: t('therapy.status_bar.missed', { time }),
    }[phase.value.phase] ?? ''
})

const EDGE = {
    upcoming: 'border-l-indigo-500',
    ready: 'border-l-indigo-500',
    live: 'border-l-green-600',
    over: 'border-l-amber-500',
    missed: 'border-l-gray-400',
}
const PILL = {
    upcoming: 'bg-gray-100 text-gray-800',
    ready: 'bg-indigo-50 text-indigo-800',
    live: 'bg-green-50 text-green-800',
    over: 'bg-amber-50 text-amber-900',
    missed: 'bg-gray-100 text-gray-700',
}
const DOT = {
    upcoming: 'bg-gray-400',
    ready: 'bg-indigo-500',
    live: 'bg-green-600',
    over: 'bg-amber-500',
    missed: 'bg-gray-400',
}

const kindLabel = computed(() => (props.kind === 'discussion' ? t('therapy.status_bar.discussion') : t('therapy.status_bar.session')))
const regionLabel = computed(() => (props.kind === 'discussion' ? t('therapy.status_bar.discussion_region') : t('therapy.status_bar.session_region')))
const menuLabel = computed(() => (props.kind === 'discussion' ? t('therapy.status_bar.menu_discussion') : t('therapy.status_bar.menu_session')))

// Presence: the names are the channel's own, so an anonymous person shows only as the masked label.
const MAX_AVATARS = 5
const others = computed(() => othersOnline(props.participants ?? []))
const presenceText = computed(() => {
    const count = others.value.length
    if (!count) return t('therapy.status_bar.nobody_online')
    if (!props.group) return t('therapy.status_bar.online_one', { name: others.value[0].name })

    return tChoice('therapy.status_bar.online_count', count, { count })
})
const groupNames = computed(() => (props.group ? others.value.map((person) => person.name).join(', ') : ''))

const hasDetails = computed(() => props.actions.some((action) => action.key === 'details'))

// The "⋯" menu (the WAI-ARIA menu button pattern): Enter, Space or Down opens it on its first item, Up on its last;
// Up/Down/Home/End move; Escape closes it back onto the button; Tab or a click elsewhere just closes it.
const menuId = useId()
const buttonId = useId()
const menuOpen = ref(false)
const root = ref(null)
const menuButton = ref(null)
// Function refs (review N1), in the menu's order.
let menuItems = []
const setMenuItem = (index) => (el) => { if (el) menuItems[index] = el }
onBeforeUpdate(() => { menuItems = [] })

function focusItem(index) {
    const items = menuItems.filter(Boolean)
    if (!items.length) return
    items[(index + items.length) % items.length]?.focus()
}

// The button, or -- when it went with the action chosen (review N4) -- the bar itself, so focus isn't lost.
function focusMenuButton() {
    nextTick(() => {
        const target = menuButton.value?.isConnected ? menuButton.value : root.value
        target?.focus()
    })
}

function openMenu(at = 0) {
    menuOpen.value = true
    nextTick(() => focusItem(at === 'last' ? props.actions.length - 1 : at))
}

function closeMenu(returnFocus = true) {
    if (!menuOpen.value) return
    menuOpen.value = false
    if (returnFocus) focusMenuButton()
}

function toggleMenu() {
    if (menuOpen.value) closeMenu()
    else openMenu(0)
}

function onButtonKeydown(event) {
    if (event.key === 'ArrowDown') {
        event.preventDefault()
        openMenu(0)
    } else if (event.key === 'ArrowUp') {
        event.preventDefault()
        openMenu('last')
    }
}

function onMenuKeydown(event) {
    const items = menuItems.filter(Boolean)
    const current = items.indexOf(document.activeElement)
    const moves = {
        ArrowDown: current + 1,
        ArrowUp: current - 1,
        Home: 0,
        End: items.length - 1,
    }

    if (event.key in moves) {
        event.preventDefault()
        focusItem(moves[event.key])
    } else if (event.key === 'Escape') {
        event.preventDefault()
        closeMenu()
    } else if (event.key === 'Tab') {
        closeMenu(false)
    }
}

// While an action runs, the items stay focusable but do nothing (review N3).
function choose(action) {
    if (props.primaryBusy) return
    closeMenu()
    emit('action', action.key)
}

function onPointerDown(event) {
    if (menuOpen.value && !root.value?.contains(event.target)) closeMenu(false)
}

watch(menuOpen, (open) => {
    if (open) document.addEventListener('pointerdown', onPointerDown)
    else document.removeEventListener('pointerdown', onPointerDown)
})

// A menu whose actions all went (the session moved on) closes.
watch(() => props.actions.length, (length) => {
    if (!length) closeMenu(false)
})

onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', onPointerDown)
})
</script>

<template>
    <div
        v-if="phase.phase !== 'finished'"
        ref="root"
        tabindex="-1"
        :class="sticky && running ? 'sticky top-0 z-20 bg-stone-100 sm:static sm:bg-transparent' : ''"
        class="py-2 focus:outline-none"
    >
        <section
            :aria-label="regionLabel"
            class="rounded-lg border border-gray-200 border-l-4 bg-white p-3 shadow-sm sm:p-4"
            :class="EDGE[phase.phase]"
        >
            <div class="flex items-start gap-3">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold"
                            :class="PILL[phase.phase]"
                        >
                            <span class="h-2 w-2 shrink-0 rounded-full" :class="DOT[phase.phase]" aria-hidden="true"></span>
                            {{ pillText }}
                        </span>
                        <span class="text-xs text-gray-500">{{ kindLabel }}</span>
                    </div>
                    <!-- A menu with "details" makes the name open them too: one tap or key press. -->
                    <button
                        v-if="hasDetails"
                        type="button"
                        class="mt-1 block max-w-full break-words rounded text-left font-semibold text-gray-900 underline-offset-2 hover:underline focus:outline-none focus:ring-2 focus:ring-indigo-500"
                        @click="emit('action', 'details')"
                    >{{ item.name }}</button>
                    <p v-else class="mt-1 break-words font-semibold text-gray-900">{{ item.name }}</p>

                    <div v-if="participants" class="mt-1 flex flex-wrap items-center gap-2 text-sm text-gray-700">
                        <span v-if="group && others.length" class="flex -space-x-2" aria-hidden="true">
                            <span
                                v-for="person in others.slice(0, MAX_AVATARS)"
                                :key="person.id"
                                class="relative inline-flex h-7 w-7 items-center justify-center rounded-full border-2 border-white bg-gray-200 text-gray-600"
                            >
                                <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                                    <path d="M10 10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 8a7 7 0 1 1 14 0H3Z" />
                                </svg>
                                <span class="absolute -bottom-0.5 -right-0.5 h-2.5 w-2.5 rounded-full border-2 border-white bg-green-600"></span>
                            </span>
                            <span
                                v-if="others.length > MAX_AVATARS"
                                class="inline-flex h-7 min-w-[1.75rem] items-center justify-center rounded-full border-2 border-white bg-gray-100 px-1 text-xs font-semibold text-gray-700"
                            >{{ t('therapy.status_bar.online_more', { count: others.length - MAX_AVATARS }) }}</span>
                        </span>
                        <span v-else-if="others.length" class="h-2 w-2 rounded-full bg-green-600" aria-hidden="true"></span>
                        <span>{{ presenceText }}</span>
                        <span v-if="groupNames" class="basis-full text-xs text-gray-500 break-words">{{ groupNames }}</span>
                    </div>
                </div>

                <div class="flex shrink-0 items-center gap-1">
                    <PrimaryButton v-if="primary" type="button" :busy="primaryBusy" @click="emit('action', primary.key)">{{ primary.label }}</PrimaryButton>

                    <div v-if="actions.length" class="relative">
                        <button
                            :id="buttonId"
                            ref="menuButton"
                            type="button"
                            class="inline-flex h-11 w-11 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100 hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            aria-haspopup="menu"
                            :aria-expanded="menuOpen ? 'true' : 'false'"
                            :aria-controls="menuOpen ? menuId : undefined"
                            :aria-label="menuLabel"
                            @click="toggleMenu"
                            @keydown="onButtonKeydown"
                        >
                            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                <path d="M4 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Zm7.5 0a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0ZM19 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Z" />
                            </svg>
                        </button>

                        <ul
                            v-if="menuOpen"
                            :id="menuId"
                            role="menu"
                            :aria-labelledby="buttonId"
                            class="absolute right-0 top-full z-30 mt-1 min-w-[13rem] rounded-md border border-gray-200 bg-white py-1 shadow-lg"
                            @keydown="onMenuKeydown"
                        >
                            <li v-for="(action, index) in actions" :key="action.key" role="none">
                                <button
                                    :ref="setMenuItem(index)"
                                    type="button"
                                    role="menuitem"
                                    tabindex="-1"
                                    :aria-disabled="primaryBusy ? 'true' : undefined"
                                    class="block w-full px-4 py-3 text-left text-sm hover:bg-gray-50 focus:bg-gray-100 focus:outline-none aria-disabled:cursor-not-allowed aria-disabled:opacity-50"
                                    :class="action.danger ? 'text-red-700' : 'text-gray-800'"
                                    @click="choose(action)"
                                >{{ action.label }}</button>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>

            <p role="status" aria-live="polite" class="text-sm text-gray-700" :class="{ 'mt-2': feedback }">{{ feedback }}</p>
        </section>
    </div>
</template>
