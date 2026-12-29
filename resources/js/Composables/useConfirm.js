// SCRUM-513: the state behind a <ConfirmDialog>, for a component with one or more confirmations.
//
//   const { dialog, ask, confirm, cancel } = useConfirm()
//   ask({ title, message, confirmLabel, variant, reason, reasonLabel }, async (reason) => { ...send it... })
//   <ConfirmDialog v-bind="dialog" @confirm="confirm" @cancel="cancel" />
//
// The action runs on Confirm with the dialog busy (it can't be closed meanwhile). It closes when the action resolves
// with nothing; resolving with a message (or throwing -- a server error's own message is used) keeps it open showing
// that message, so a typed reason isn't lost. An Inertia visit: return inertiaAsPromise(form, url, options).
// The logic is Support/confirm.js (tested in tests/js/confirm.test.mjs).
import { reactive } from 'vue'
import { t } from '@/Support/i18n'
import { CLOSED, confirmController, failureMessage as baseFailureMessage, routerVisitArgs, visitAsPromise } from '@/Support/confirm'

export function failureMessage(err) {
    return baseFailureMessage(err, t('common.errors.generic'))
}

// A useForm() form or the router, posting (or `method`) to `url`; resolves as Support/confirm.js visitAsPromise() says.
// With the router, `data` is what's sent (routerVisitArgs() puts it where that method takes it). Other options
// (preserveScroll...) pass through to the visit.
// SCRUM-569: `staleKeys` (visitAsPromise) -- an error on one of these fields shows common.errors.reload.
export function inertiaAsPromise(target, url, { method = 'post', data = {}, errorKeys, staleKeys = [], onSuccess, onError, onFinish, ...options } = {}) {
    const isForm = typeof target?.transform === 'function'

    return visitAsPromise(
        (callbacks) => (isForm
            ? target[method](url, { ...options, ...callbacks })
            : target[method](...routerVisitArgs(method, url, data, { ...options, ...callbacks }))),
        { errorKeys, generic: t('common.errors.generic'), staleKeys, stale: t('common.errors.reload'), onSuccess, onError, onFinish },
    )
}

export default function useConfirm() {
    const dialog = reactive({ ...CLOSED })
    const { ask, confirm, cancel } = confirmController(dialog, t('common.errors.generic'))

    return { dialog, ask, confirm, cancel }
}
