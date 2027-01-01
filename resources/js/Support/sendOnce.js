// SCRUM-613 (review M1): a new message is sent by its MessageBadge when it first shows (status "sending"). Switching the
// chat's view while it is on its way unmounts that badge and mounts a new one for the same message -- which sent it
// again. Each message being sent has a key (newSendKey, given by TherapyComponent's addNewMessage); this keeps one request
// per key, so a remounted badge waits on the request already made (and gets its answer) instead of making another. A
// failed send is forgotten, so trying again sends again; a sent one is forgotten once its answer has been used (forget).
// Without a key, it just sends.
export function createSendOnce() {
    const sends = new Map()

    function sendOnce(key, send) {
        if (key == null || key === '') return send()
        if (sends.has(key)) return sends.get(key)

        const request = Promise.resolve()
            .then(send)
            .catch((err) => {
                sends.delete(key)
                throw err
            })
        sends.set(key, request)

        return request
    }

    sendOnce.forget = (key) => sends.delete(key)
    sendOnce.size = () => sends.size

    return sendOnce
}

// Keys unique for the whole page load (review: a counter per chat restarted on every visit to another chat, so its first
// message reused an earlier chat's key and got that message's answer back, unsent).
let sendKeyCount = 0
const pageLoad = globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`

export function newSendKey() {
    sendKeyCount += 1

    return `sending-${pageLoad}-${sendKeyCount}`
}

// One for the page: every MessageBadge shares it.
export const sendOnce = createSendOnce()
export const forgetSend = (key) => sendOnce.forget(key)
