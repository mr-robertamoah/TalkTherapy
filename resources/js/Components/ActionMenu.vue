<script setup>
// SCRUM-515: the "⋯" menu button (the WAI-ARIA menu button pattern), shared by the session status bar's menu and the
// therapy page's "More" menu. Enter, Space or Down open it on its first item, Up on its last; Up/Down/Home/End move;
// Escape closes it back onto the button; Tab or a click elsewhere just closes it. Choosing an item emits `select` with
// its key -- the caller decides what happens (and asks first for anything destructive).
//
// The items and the button are found in the DOM (root.querySelectorAll), not through template refs, so the order is
// always the menu's own (SCRUM-514 review N1).
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'

const props = defineProps({
    // [{ key, label, danger? }]
    items: {
        type: Array,
        default: () => [],
    },
    // The button's accessible name (the menu is named by the button: aria-labelledby).
    label: {
        type: String,
        required: true,
    },
    // Visible text beside the "⋯": a SecondaryButton (its typography). Empty: an icon-only button named by `label`.
    // With text, keep `label` starting with it (label in name).
    text: {
        type: String,
        default: '',
    },
    // A separator above the first dangerous item, after safe ones.
    separateDanger: {
        type: Boolean,
        default: false,
    },
    // An action is running: the items stay focusable but are aria-disabled and do nothing (SCRUM-514 review N3).
    busy: {
        type: Boolean,
        default: false,
    },
    // () => element: where focus goes after choosing, when the chosen action took the menu away (SCRUM-514 review N4).
    fallbackFocus: {
        type: Function,
        default: null,
    },
})

const emit = defineEmits(['select'])

const menuId = useId()
const buttonId = useId()
const open = ref(false)
const root = ref(null)

// The button's shared attributes -- the same whether it is a SecondaryButton (with text) or the icon-only one.
const buttonAttrs = computed(() => ({
    id: buttonId,
    'aria-haspopup': 'menu',
    'aria-expanded': open.value ? 'true' : 'false',
    'aria-controls': open.value ? menuId : undefined,
    'aria-label': props.label,
}))

const menuItems = () => [...(root.value?.querySelectorAll('[role="menuitem"]') ?? [])]
const menuButton = () => root.value?.querySelector(`[id="${buttonId}"]`) ?? null

function focusItem(index) {
    const items = menuItems()
    if (!items.length) return
    items[(index + items.length) % items.length]?.focus()
}

// The button, or -- when it went with the action chosen -- the caller's fallback, so focus isn't lost.
function focusButton() {
    nextTick(() => {
        const button = menuButton()
        const target = button?.isConnected ? button : props.fallbackFocus?.()
        target?.focus()
    })
}

function openMenu(at = 0) {
    open.value = true
    nextTick(() => focusItem(at === 'last' ? menuItems().length - 1 : at))
}

function closeMenu(returnFocus = true) {
    if (!open.value) return
    open.value = false
    if (returnFocus) focusButton()
}

function toggle() {
    if (open.value) closeMenu()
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
    const items = menuItems()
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

function choose(item) {
    if (props.busy) return
    closeMenu()
    emit('select', item.key)
}

function startsDanger(index) {
    return props.separateDanger && index > 0 && props.items[index].danger && !props.items[index - 1].danger
}

function onPointerDown(event) {
    if (open.value && !root.value?.contains(event.target)) closeMenu(false)
}

watch(open, (isOpen) => {
    if (isOpen) document.addEventListener('pointerdown', onPointerDown)
    else document.removeEventListener('pointerdown', onPointerDown)
})

// A menu whose items all went (the session moved on) closes.
watch(() => props.items.length, (length) => {
    if (!length) closeMenu(false)
})

onBeforeUnmount(() => document.removeEventListener('pointerdown', onPointerDown))
</script>

<template>
    <div v-if="items.length" ref="root" class="relative">
        <SecondaryButton v-if="text" v-bind="buttonAttrs" @click="toggle" @keydown="onButtonKeydown">
            <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path d="M4 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Zm7.5 0a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0ZM19 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Z" />
            </svg>
            <span>{{ text }}</span>
        </SecondaryButton>
        <button
            v-else
            v-bind="buttonAttrs"
            type="button"
            class="inline-flex h-11 w-11 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100 hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500"
            @click="toggle"
            @keydown="onButtonKeydown"
        >
            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path d="M4 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Zm7.5 0a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0ZM19 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Z" />
            </svg>
        </button>

        <ul
            v-if="open"
            :id="menuId"
            role="menu"
            :aria-labelledby="buttonId"
            class="absolute right-0 top-full z-30 mt-1 min-w-[13rem] rounded-md border border-gray-200 bg-white py-1 shadow-lg"
            @keydown="onMenuKeydown"
        >
            <template v-for="(item, index) in items" :key="item.key">
                <li v-if="startsDanger(index)" role="separator" class="my-1 border-t border-gray-200"></li>
                <li role="none">
                    <button
                        type="button"
                        role="menuitem"
                        tabindex="-1"
                        :aria-disabled="busy ? 'true' : undefined"
                        class="block w-full px-4 py-3 text-left text-sm hover:bg-gray-50 focus:bg-gray-100 focus:outline-none aria-disabled:cursor-not-allowed aria-disabled:opacity-50"
                        :class="item.danger ? 'text-red-700' : 'text-gray-800'"
                        @click="choose(item)"
                    >{{ item.label }}</button>
                </li>
            </template>
        </ul>
    </div>
</template>
