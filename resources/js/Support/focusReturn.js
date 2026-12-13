// SCRUM-513: where focus goes when a dialog closes, free of Vue and the DOM so the Node tests can run it
// (Composables/useFocusTrap.js calls it a tick after the close, once the page has settled).
//
// `entry` is the closed dialog's trap: { opener, beneath, container() } -- `beneath` the trap that was on top when it
// opened. `stack` is the traps still open, last on top. Focus goes back to the opener while it's still on the page;
// failing that (a delete removed it), to the opener of the dialog beneath, and so on down; failing all of those, to the
// dialog still on top. Never outside the dialog still on top, which would break its trap -- and if focus is already in
// it (`active`), it stays there. Null: leave focus be.
export function focusTargetAfterClose(entry, stack, active = null) {
    const top = stack[stack.length - 1] ?? null
    const topContainer = top?.container?.() ?? null
    const seen = new Set()

    let target = null
    for (let trap = entry; trap && !seen.has(trap); trap = trap.beneath) {
        seen.add(trap)
        if (trap.opener?.isConnected) {
            target = trap.opener
            break
        }
    }

    if (topContainer && (!target || !topContainer.contains(target))) {
        return active && topContainer.contains(active) ? null : topContainer
    }

    return target
}
