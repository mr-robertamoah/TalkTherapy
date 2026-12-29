// SCRUM-513: what a <ConfirmDialog> does once asked, free of Vue and the translations so the Node tests can run it
// (useConfirm() and inertiaAsPromise() in Composables/useConfirm.js wrap these with a reactive state and t()).

export const CLOSED = Object.freeze({
    show: false,
    title: '',
    message: '',
    confirmLabel: undefined,
    cancelLabel: undefined,
    variant: 'danger',
    reason: 'none',
    reasonLabel: '',
    // SCRUM-538: reset with the rest, so one dialog's limit doesn't carry over to the next (undefined: the default).
    reasonMax: undefined,
    busy: false,
    error: '',
})

// What a failed request says: a reason's own validation message first, then the app's two failure shapes.
export function failureMessage(err, generic) {
    const data = err?.response?.data

    return data?.errors?.reason?.[0] ?? data?.error ?? data?.message ?? generic
}

// Drives `dialog` (a plain or reactive object shaped like CLOSED). The action runs on confirm with the dialog busy;
// resolving with nothing closes it, resolving with a message -- or throwing -- keeps it open with that message, so a
// typed reason isn't lost. `generic` is the message when a failure says nothing itself.
export function confirmController(dialog, generic) {
    let action = null

    function ask(options, onConfirm) {
        Object.assign(dialog, CLOSED, options, { show: true, busy: false, error: '' })
        action = onConfirm
    }

    function close() {
        Object.assign(dialog, { show: false, busy: false, error: '' })
        action = null
    }

    async function confirm(reason) {
        if (!action || dialog.busy) return

        dialog.busy = true
        dialog.error = ''
        try {
            const problem = await action(reason)
            if (problem) {
                dialog.error = typeof problem === 'string' ? problem : generic
                dialog.busy = false
                return
            }
            close()
        } catch (err) {
            dialog.error = failureMessage(err, generic)
            dialog.busy = false
        }
    }

    function cancel() {
        if (!dialog.busy) close()
    }

    return { ask, confirm, cancel }
}

// An Inertia visit as a promise that always settles, once: nothing on success, else the first message found under
// `errorKeys`, else `generic` -- and `generic` from onFinish if neither came (a cancelled or interrupted visit), so a
// dialog waiting on it is never left busy. `start(callbacks)` makes the visit with the callbacks given.
// SCRUM-569: `staleKeys` -- fields the page always sends itself (e.g. `simulated`, the kind of balance shown); an error on
// one of them, with none of errorKeys, means the page is out of date (opened before a deploy), so `stale` is shown
// ("please reload") rather than the generic message.
export function visitAsPromise(start, { errorKeys = ['reason', 'alert'], generic, staleKeys = [], stale, onSuccess, onError, onFinish } = {}) {
    return new Promise((resolve) => {
        let settled = false
        const settle = (value) => {
            if (settled) return
            settled = true
            resolve(value)
        }

        start({
            onSuccess: (page) => {
                onSuccess?.(page)
                settle()
            },
            onError: (errors) => {
                onError?.(errors)
                settle(errorKeys.map((key) => errors?.[key]).find(Boolean)
                    ?? (stale && staleKeys.some((key) => errors?.[key]) ? stale : generic))
            },
            onFinish: (visit) => {
                onFinish?.(visit)
                settle(generic)
            },
        })
    })
}

// SCRUM-538: the arguments for router[method](...): post/put/patch take (url, data, options), but delete and get take
// (url, options) -- their data travels as the `data` option (else the options, callbacks and all, were read as data).
export function routerVisitArgs(method, url, data, options) {
    return ['delete', 'get'].includes(method) ? [url, { data, ...options }] : [url, data, options]
}
