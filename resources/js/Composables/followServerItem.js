// SCRUM-539 (browser QA): copies the server's copy of an item -- a page prop such as the therapy's activeSession -- into
// the page's local state when the server's copy changes, and only then. (Relative imports only: it also runs in Node,
// tests/js/followServerItem.test.mjs.)
//
// It replaces a `watchEffect` that did the copy and then called startTimer(). A watchEffect tracks everything its body
// reads, and startTimer() reads the timer state and the local item. Ending a session (HELD) flips the timer
// (useTherapyState stops timing a finished session), which re-ran that effect and copied the stale prop -- still
// HELD_CONFIRMATION -- back over the server's answer, so "End session for you" stayed until a reload. A `watch`
// reads only `source`; its callback is never tracked.
//
// source: a getter for the server's item; target: the page's ref; onSet(item): run after copying (e.g. startTimer).
import { watch } from 'vue'

export function followServerItem(source, target, onSet = () => {}) {
    return watch(source, (item) => {
        if (!item?.id) return

        target.value = item
        onSet(item)
    }, { immediate: true })
}
