// SCRUM-394: keyboard focus stays inside an open dialog (Tab and Shift+Tab wrap around), moves into it
// when it opens, and goes back to whatever opened it when it closes. Only the dialog opened last traps
// focus -- and (isTop) closes on Escape -- so a dialog opened from another works as expected.
// Content teleported elsewhere counts as outside a dialog, unless it's marked [data-trap-include] -- SCRUM-512: a
// persistent error Alert is, so a keyboard user can reach its close button with a dialog open. A nested Modal/MiniModal
// is fine (it has its own trap). The first focus skips [data-initial-focus-skip] (the header's X, SCRUM-510).
import { nextTick, onUnmounted, watch } from 'vue'
import { focusTargetAfterClose } from '@/Support/focusReturn'

const FOCUSABLE = ['a[href]', 'button:not([disabled])', 'input:not([disabled]):not([type="hidden"])', 'select:not([disabled])', 'textarea:not([disabled])', '[tabindex]']
    .map((selector) => `${selector}:not([tabindex="-1"])`).join(', ')

// The open dialogs, last opened last.
const stack = []

function focusables(container) {
    return [...container.querySelectorAll(FOCUSABLE)].filter((el) => el.getClientRects().length > 0)
}

// The dialog's own items, then those of anything outside it marked [data-trap-include].
function included(container) {
    return [...document.querySelectorAll('[data-trap-include]')].filter((el) => !container.contains(el)).flatMap(focusables)
}

function inCycle(container, el) {
    return container.contains(el) || !!el?.closest?.('[data-trap-include]')
}

export default function useFocusTrap(containerRef, show) {
    // SCRUM-513: the opener and the trap beneath live on the entry, so a dialog closing over this one can fall back to
    // them (Support/focusReturn.js).
    const entry = { opener: null, beneath: null, container: () => containerRef.value }
    const isTop = () => stack[stack.length - 1] === entry

    function onKeydown(event) {
        if (event.key !== 'Tab' || !isTop()) return
        const container = containerRef.value
        if (!container) return

        const own = focusables(container)
        const extra = included(container)
        const items = [...own, ...extra]
        if (!items.length) {
            event.preventDefault()
            container.focus()
            return
        }

        const first = items[0]
        const last = items[items.length - 1]
        // The dialog itself focused (a click on its text) counts as "not on an item" (review).
        const onItem = inCycle(container, document.activeElement) && document.activeElement !== container
        // The step between the dialog and what's included isn't the page's tab order, so it's made here.
        if (extra.length && own.length && !event.shiftKey && document.activeElement === own[own.length - 1]) {
            event.preventDefault()
            extra[0].focus()
        } else if (extra.length && own.length && event.shiftKey && document.activeElement === extra[0]) {
            event.preventDefault()
            own[own.length - 1].focus()
        } else if (event.shiftKey && (document.activeElement === first || !onItem)) {
            event.preventDefault()
            last.focus()
        } else if (!event.shiftKey && (document.activeElement === last || !onItem)) {
            event.preventDefault()
            first.focus()
        }
    }

    function open() {
        if (stack.includes(entry)) return
        entry.opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
        entry.beneath = stack[stack.length - 1] ?? null
        stack.push(entry)
        document.addEventListener('keydown', onKeydown)
        nextTick(() => {
            const container = containerRef.value
            // Already on one of its items -- the dialog itself focused (SCRUM-513: a dialog closing in the same tick may
            // have put it there) still moves on to the first item.
            if (!container || (container.contains(document.activeElement) && document.activeElement !== container)) return
            // An autofocus field first, else the first focusable, else the dialog itself.
            const items = focusables(container)
            const target = items.find((el) => el.hasAttribute('autofocus'))
                ?? items.find((el) => !el.hasAttribute('data-initial-focus-skip'))
                ?? items[0]
                ?? container
            target.focus()
        })
    }

    function close() {
        const at = stack.indexOf(entry)
        if (at === -1) return
        stack.splice(at, 1)
        document.removeEventListener('keydown', onKeydown)
        // SCRUM-513: a tick later, once the page has settled (a delete has removed its row, the dialog beneath has
        // closed too): back to the opener, or failing that the nearest one still on the page (Support/focusReturn.js).
        nextTick(() => focusTargetAfterClose(entry, stack, document.activeElement)?.focus?.())
    }

    watch(show, (isOpen) => (isOpen ? open() : close()), { immediate: true })
    onUnmounted(close)

    return { isTop }
}
