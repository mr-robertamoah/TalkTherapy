// SCRUM-513: the confirmation dialog's controller (what useConfirm() runs), the Inertia-visit promise the admin pages
// confirm with, and where focus goes when a dialog closes (useFocusTrap).
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { CLOSED, confirmController, failureMessage, visitAsPromise } from '../../resources/js/Support/confirm.js'
import { focusTargetAfterClose } from '../../resources/js/Support/focusReturn.js'

const GENERIC = 'Something went wrong.'

function controller() {
    const dialog = { ...CLOSED }

    return { dialog, ...confirmController(dialog, GENERIC) }
}

describe('confirmController', () => {
    it('opens with the options given, on a fresh state', () => {
        const { dialog, ask } = controller()
        dialog.error = 'old'
        ask({ title: 'Delete this note?', reason: 'required' }, () => {})

        assert.equal(dialog.show, true)
        assert.equal(dialog.title, 'Delete this note?')
        assert.equal(dialog.reason, 'required')
        assert.equal(dialog.variant, 'danger')
        assert.equal(dialog.error, '')
    })

    it('runs the action with the reason, busy meanwhile, and closes when it resolves with nothing', async () => {
        const { dialog, ask, confirm } = controller()
        let seen
        let busyWhileRunning
        ask({ title: 'Reject?' }, async (reason) => {
            seen = reason
            busyWhileRunning = dialog.busy
        })

        await confirm('Not this quarter.')

        assert.equal(seen, 'Not this quarter.')
        assert.equal(busyWhileRunning, true)
        assert.equal(dialog.show, false)
        assert.equal(dialog.busy, false)
    })

    it('stays open with a returned message, so the typed reason is kept', async () => {
        const { dialog, ask, confirm } = controller()
        ask({ title: 'Reject?' }, async () => 'Already answered.')

        await confirm('why')

        assert.equal(dialog.show, true)
        assert.equal(dialog.busy, false)
        assert.equal(dialog.error, 'Already answered.')
    })

    it('stays open on a thrown error, with the server\'s own message', async () => {
        const { dialog, ask, confirm } = controller()
        ask({ title: 'Reject?' }, async () => {
            throw { response: { data: { errors: { reason: ['The reason field is required.'] } } } }
        })

        await confirm('')

        assert.equal(dialog.show, true)
        assert.equal(dialog.error, 'The reason field is required.')
    })

    it('can\'t be cancelled, or confirmed twice, while busy', async () => {
        const { dialog, ask, confirm, cancel } = controller()
        let runs = 0
        let finish
        ask({ title: 'Remove?' }, () => {
            runs++
            return new Promise((resolve) => { finish = resolve })
        })

        const first = confirm(null)
        cancel()
        await confirm(null)
        assert.equal(dialog.show, true)
        assert.equal(runs, 1)

        finish()
        await first
        assert.equal(dialog.show, false)
    })

    it('cancels when idle, and then ignores a late confirm', async () => {
        const { dialog, ask, confirm, cancel } = controller()
        let ran = false
        ask({ title: 'Remove?' }, () => { ran = true })

        cancel()
        await confirm(null)

        assert.equal(dialog.show, false)
        assert.equal(ran, false)
    })
})

describe('failureMessage', () => {
    it('prefers the reason\'s validation message, then error, then message, then the generic line', () => {
        assert.equal(failureMessage({ response: { data: { errors: { reason: ['r'] }, error: 'e' } } }, GENERIC), 'r')
        assert.equal(failureMessage({ response: { data: { error: 'e', message: 'm' } } }, GENERIC), 'e')
        assert.equal(failureMessage({ response: { data: { message: 'm' } } }, GENERIC), 'm')
        assert.equal(failureMessage(new Error('Network Error'), GENERIC), GENERIC)
    })
})

describe('visitAsPromise', () => {
    it('resolves with nothing on success, even though onFinish follows', async () => {
        let succeeded = false
        const result = await visitAsPromise((cb) => { cb.onSuccess({}); cb.onFinish({}) }, { generic: GENERIC, onSuccess: () => { succeeded = true } })

        assert.equal(result, undefined)
        assert.equal(succeeded, true)
    })

    it('resolves with the first error found under the keys, else the generic line', async () => {
        assert.equal(await visitAsPromise((cb) => { cb.onError({ alert: 'Refused.', reason: 'Say why.' }); cb.onFinish({}) }, { generic: GENERIC }), 'Say why.')
        assert.equal(await visitAsPromise((cb) => { cb.onError({ percentage: 'Too high.' }); cb.onFinish({}) }, { generic: GENERIC, errorKeys: ['percentage'] }), 'Too high.')
        assert.equal(await visitAsPromise((cb) => { cb.onError({ other: 'x' }) }, { generic: GENERIC }), GENERIC)
    })

    // SCRUM-569: an error on a field the page sends itself means the page is out of date -- "please reload".
    it('resolves with the stale line for an error on a stale key, unless an error key has a message', async () => {
        const options = { generic: GENERIC, staleKeys: ['simulated'], stale: 'Reload.', errorKeys: ['alert'] }

        assert.equal(await visitAsPromise((cb) => { cb.onError({ simulated: 'Required.' }) }, options), 'Reload.')
        assert.equal(await visitAsPromise((cb) => { cb.onError({ simulated: 'Required.', alert: 'Refused.' }) }, options), 'Refused.')
        assert.equal(await visitAsPromise((cb) => { cb.onError({ other: 'x' }) }, options), GENERIC)
    })

    it('always settles: a visit that only finishes (cancelled, interrupted) resolves with the generic line', async () => {
        assert.equal(await visitAsPromise((cb) => cb.onFinish({ cancelled: true }), { generic: GENERIC }), GENERIC)
    })
})

describe('focusTargetAfterClose', () => {
    const el = (connected = true) => ({ isConnected: connected })
    const container = (...inside) => ({ contains: (node) => inside.includes(node) })

    it('returns to the opener while it is still on the page', () => {
        const opener = el()

        assert.equal(focusTargetAfterClose({ opener, beneath: null }, []), opener)
    })

    it('falls back to the opener of the dialog that was beneath, when its own opener has gone', () => {
        const menuOpener = el()
        const menu = { opener: menuOpener, beneath: null }

        assert.equal(focusTargetAfterClose({ opener: el(false), beneath: menu }, []), menuOpener)
    })

    it('falls back to the dialog still on top when no opener is left, but never steals focus already in it', () => {
        const topBox = container()
        const top = { opener: el(), container: () => topBox }
        const closed = { opener: el(false), beneath: null }

        assert.equal(focusTargetAfterClose(closed, [top]), topBox)

        const field = el()
        const busyBox = container(field)
        assert.equal(focusTargetAfterClose(closed, [{ container: () => busyBox }], field), null)
    })

    it('keeps focus inside the dialog still open: an opener outside it gives way to it', () => {
        const outside = el()
        const insideButton = el()
        const topBox = container(insideButton)
        const top = { container: () => topBox }

        assert.equal(focusTargetAfterClose({ opener: insideButton, beneath: top }, [top]), insideButton)
        assert.equal(focusTargetAfterClose({ opener: outside, beneath: null }, [top]), topBox)
    })

    it('gives up (null) when nothing is left, and survives a cycle of traps', () => {
        const a = { opener: el(false) }
        const b = { opener: el(false), beneath: a }
        a.beneath = b

        assert.equal(focusTargetAfterClose(a, []), null)
    })
})
