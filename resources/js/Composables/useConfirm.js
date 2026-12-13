// SCRUM-513: the state behind a <ConfirmDialog>, for a component with one or more confirmations.
//
//   const { dialog, ask, confirm, cancel } = useConfirm()
//   ask({ title, message, confirmLabel, variant, reason, reasonLabel }, async (reason) => { ...send it... })
//   <ConfirmDialog v-bind="dialog" @confirm="confirm" @cancel="cancel" />
//
// The action runs on Confirm with the dialog busy (it can't be closed meanwhile). It closes when the action resolves
// with nothing; resolving with a message (or throwing -- a server error's own message is used) keeps it open showing
// that message, so a typed reason isn't lost.
import { reactive } from 'vue'
import { t } from '@/Support/i18n'

const CLOSED = {
    show: false,
    title: '',
    message: '',
    confirmLabel: undefined,
    cancelLabel: undefined,
    variant: 'danger',
    reason: 'none',
    reasonLabel: '',
    busy: false,
    error: '',
}

// What a failed request says: a reason's own validation message first, then the app's two failure shapes.
export function failureMessage(err) {
    const data = err?.response?.data

    return data?.errors?.reason?.[0] ?? data?.error ?? data?.message ?? t('common.errors.generic')
}

export default function useConfirm() {
    const dialog = reactive({ ...CLOSED })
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
                dialog.error = problem
                dialog.busy = false
                return
            }
            close()
        } catch (err) {
            dialog.error = failureMessage(err)
            dialog.busy = false
        }
    }

    function cancel() {
        if (!dialog.busy) close()
    }

    return { dialog, ask, confirm, cancel }
}
