// SCRUM-558 (M5): "Something's wrong with this session" -- what went wrong goes to an administrator, who decides the
// session's end (it isn't confirmed automatically meanwhile). Shared by the therapy page and the chat page: the same
// dialog (useConfirm's ask, a required reason) and the same request. The dialog stays open with the server's message on
// failure; onSent gets the server's reply ({ message, session }).
import axios from 'axios'

export function askDisputeSession({ ask, t, session, onSent }) {
    if (!session?.id) return

    ask(
        {
            title: t('sessions.dispute.title'),
            message: t('sessions.dispute.message'),
            confirmLabel: t('sessions.dispute.confirm'),
            variant: 'primary',
            reason: 'required',
            reasonLabel: t('sessions.dispute.reason_label'),
            reasonMax: 1000,
        },
        async (reason) => {
            const res = await axios.post(route('api.sessions.end_dispute', session.id), { reason })
            onSent(res.data)
        }
    )
}
