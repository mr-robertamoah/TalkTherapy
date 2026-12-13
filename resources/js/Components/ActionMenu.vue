<script setup>
// SCRUM-515: the "⋯" menu button (the WAI-ARIA menu button pattern), shared by the session status bar's menu and the
// therapy page's "More" menu. Enter, Space or Down open it on its first item, Up on its last; Up/Down/Home/End move;
// Escape closes it back onto the button; Tab or a click elsewhere just closes it. Choosing an item emits `select` with
// its key -- the caller decides what happens (and asks first for anything destructive).
import { nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'

const props = defineProps({
    // [{ key, label, danger? }]
    items: {
        type: Array,
        default: () => [],
    },
    // The button's and the menu's accessible name.
    label: {
        type: String,
        required: true,
    },
    // Visible text beside the "⋯" (empty: an icon-only button, named by `label` alone -- keep `label` starting with it).
    text: {
        type: String,
        default: '',
    },
    // A rule above the first dangerous item, after safe ones.
    separateDanger: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['select'])

const menuId = useId()
const open = ref(false)
const root = ref(null)
const button = ref(null)
const menuItems = ref([])

function focusItem(index) {
    const items = menuItems.value
    if (!items.length) return
    items[(index + items.length) % items.length]?.focus()
}

function openMenu(at = 0) {
    open.value = true
    nextTick(() => focusItem(at === 'last' ? props.items.length - 1 : at))
}

function closeMenu(returnFocus = true) {
    if (!open.value) return
    open.value = false
    if (returnFocus) button.value?.focus()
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
    const current = menuItems.value.indexOf(document.activeElement)
    const moves = {
        ArrowDown: current + 1,
        ArrowUp: current - 1,
        Home: 0,
        End: menuItems.value.length - 1,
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
        <button
            ref="button"
            type="button"
            class="inline-flex items-center justify-center rounded-md focus:outline-none focus:ring-2 focus:ring-indigo-500"
            :class="text
                ? 'min-h-[44px] gap-1.5 border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 shadow-sm hover:bg-gray-50'
                : 'h-11 w-11 text-gray-600 hover:bg-gray-100 hover:text-gray-900'"
            aria-haspopup="menu"
            :aria-expanded="open ? 'true' : 'false'"
            :aria-controls="open ? menuId : undefined"
            :aria-label="label"
            @click="toggle"
            @keydown="onButtonKeydown"
        >
            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path d="M4 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Zm7.5 0a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0ZM19 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Z" />
            </svg>
            <span v-if="text">{{ text }}</span>
        </button>

        <ul
            v-if="open"
            :id="menuId"
            role="menu"
            :aria-label="label"
            class="absolute right-0 top-full z-30 mt-1 min-w-[13rem] rounded-md border border-gray-200 bg-white py-1 shadow-lg"
            @keydown="onMenuKeydown"
        >
            <li
                v-for="(item, index) in items"
                :key="item.key"
                role="none"
                :class="{ 'mt-1 border-t border-gray-200 pt-1': startsDanger(index) }"
            >
                <button
                    ref="menuItems"
                    type="button"
                    role="menuitem"
                    tabindex="-1"
                    class="block w-full px-4 py-3 text-left text-sm hover:bg-gray-50 focus:bg-gray-100 focus:outline-none"
                    :class="item.danger ? 'text-red-700' : 'text-gray-800'"
                    @click="choose(item)"
                >{{ item.label }}</button>
            </li>
        </ul>
    </div>
</template>
