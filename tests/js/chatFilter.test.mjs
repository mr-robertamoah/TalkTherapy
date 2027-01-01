// SCRUM-613: resources/js/Support/chatFilter.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { defaultSession, ensureEntry, mergeSession, nextPage, pickerGroups, prependMessage, replaceMessage, replaceSent, topicNames, topicsInView } from '../../resources/js/Support/chatFilter.js'
import { createSendOnce, newSendKey } from '../../resources/js/Support/sendOnce.js'

const session = (id, extra = {}) => ({ id, hasMessages: false, contentGated: false, ...extra })

describe('defaultSession', () => {
    it('opens on the first session with messages, in the order the server sent them', () => {
        const sessions = [session(9), session(4, { hasMessages: true }), session(2, { hasMessages: true })]

        assert.equal(defaultSession(sessions).id, 4)
    })

    it('never opens on a gated session, whatever it says', () => {
        const sessions = [session(5, { hasMessages: true, contentGated: true }), session(3, { hasMessages: true })]

        assert.equal(defaultSession(sessions).id, 3)
    })

    it('opens on nothing when no session has messages, or there are none', () => {
        assert.equal(defaultSession([session(1), session(2, { hasMessages: undefined })]), null)
        assert.equal(defaultSession([]), null)
        assert.equal(defaultSession(), null)
    })
})

describe('pickerGroups', () => {
    it('puts sessions with messages first, each group in the list order', () => {
        const groups = pickerGroups([session(1), session(2, { hasMessages: true }), session(3, { hasMessages: true, contentGated: true }), session(4, { hasMessages: true })])

        assert.deepEqual(groups.withMessages.map((s) => s.id), [2, 4])
        assert.deepEqual(groups.withoutMessages.map((s) => s.id), [1, 3])
    })
})

describe('topicNames and topicsInView', () => {
    it('names topics from several lists, the first name given winning, skipping empty lists', () => {
        const names = topicNames([{ id: 1, name: 'Sleep' }], null, [{ id: 1, name: 'Other' }, { id: 2, name: 'Work' }], { id: 3, name: 'Single' })

        assert.deepEqual(names, { 1: 'Sleep', 2: 'Work', 3: 'Single' })
    })

    it('offers each topic a message in view has, once, in the order first seen -- never a current-topic line', () => {
        const messages = [
            { id: 10, topicId: 2 },
            { id: 9, topicId: null },
            { id: 8, topicId: 1 },
            { id: 7, topicId: 2 },
            { id: 1, name: 'Sleep', scroll: true },
            { id: 6, topicId: '' },
            { id: 5, topicId: 7 },
        ]

        assert.deepEqual(topicsInView(messages, { 1: 'Sleep', 2: 'Work' }, 'A topic'), [
            { id: 2, name: 'Work' },
            { id: 1, name: 'Sleep' },
            { id: 7, name: 'A topic' },
        ])
    })

    it('offers nothing when no message in view has a topic (the filter stays hidden)', () => {
        assert.deepEqual(topicsInView([{ id: 1 }, { id: 2, topicId: null }], {}), [])
        assert.deepEqual(topicsInView(), [])
    })
})

describe('message lists (the crash after setting a current topic)', () => {
    it('adds a message to a list that was never made, instead of throwing', () => {
        const cache = {}

        assert.doesNotThrow(() => prependMessage(cache, 12, { content: 'hello', topicId: 3 }))
        assert.deepEqual(cache[12].data, [{ content: 'hello', topicId: 3 }])
        assert.equal(cache[12].page, 1)
        assert.equal(cache[12].loaded, false)
    })

    it('puts a new message first, and leaves one already listed alone', () => {
        const cache = {}
        ensureEntry(cache, 'a').data = [{ id: 1 }]

        assert.equal(prependMessage(cache, 'a', { id: 2 }), true)
        assert.equal(prependMessage(cache, 'a', { id: 1 }), false)
        assert.deepEqual(cache.a.data.map((m) => m.id), [2, 1])
    })

    it('always adds a message still being sent (no id yet), and ignores nothing to add', () => {
        const cache = {}

        prependMessage(cache, 'a', { content: 'one' })
        prependMessage(cache, 'a', { content: 'two' })
        assert.equal(cache.a.data.length, 2)
        assert.equal(prependMessage(cache, 'a', null), false)
        assert.equal(prependMessage(cache, null, { id: 1 }), false)
    })

    it('a current-topic line sharing an id with a message is not that message', () => {
        const cache = {}
        ensureEntry(cache, 'a').data = [{ id: 4, name: 'Sleep' }]

        assert.equal(prependMessage(cache, 'a', { id: 4 }), true)
    })

    it('ensureEntry keeps a list that is already there', () => {
        const cache = { a: { data: [{ id: 1 }], page: 2, loaded: true } }

        assert.equal(ensureEntry(cache, 'a'), cache.a)
    })
})

describe('replaceMessage and nextPage', () => {
    it('replaces a listed message in place, and changes nothing for one not listed', () => {
        const list = [{ id: 1, content: 'a' }, { id: 2, content: 'b' }]

        assert.equal(replaceMessage(list, { id: 2, content: 'edited' }), true)
        assert.equal(list[1].content, 'edited')
        assert.equal(replaceMessage(list, { id: 3, content: 'x' }), false)
        assert.equal(list.length, 2)
        assert.equal(replaceMessage(undefined, { id: 1 }), false)
    })

    it('keeps the key a message was sent under', () => {
        const list = [{ id: 5, content: 'a', clientKey: 'sending-1' }]

        replaceMessage(list, { id: 5, content: 'edited' })
        assert.deepEqual(list[0], { id: 5, content: 'edited', clientKey: 'sending-1' })
    })

    it('asks for the next page while there is one, then stops', () => {
        assert.equal(nextPage({ page: 1 }, true), 2)
        assert.equal(nextPage({ page: 3 }, false), 0)
    })
})

describe('replaceSent (review L3)', () => {
    it('finds the copy being sent by its key, wherever it now is, and keeps the key', () => {
        const list = [{ content: 'newer', clientKey: 'sending-2' }, { id: 3 }, { content: 'mine', clientKey: 'sending-1' }]

        assert.equal(replaceSent(list, 'sending-1', { id: 9, content: 'mine' }), true)
        assert.deepEqual(list[2], { id: 9, content: 'mine', clientKey: 'sending-1' })
        assert.equal(list[0].clientKey, 'sending-2')
    })

    it('changes nothing without a key, or for a key not listed', () => {
        const list = [{ id: 1 }]

        assert.equal(replaceSent(list, null, { id: 2 }), false)
        assert.equal(replaceSent(list, 'sending-5', { id: 2 }), false)
        assert.deepEqual(list, [{ id: 1 }])
    })
})

describe('mergeSession (review M2)', () => {
    it('keeps what only the list knows when a session is updated', () => {
        assert.deepEqual(
            mergeSession({ id: 1, status: 'PENDING', hasMessages: true }, { id: 1, status: 'HELD' }),
            { id: 1, status: 'HELD', hasMessages: true },
        )
        assert.deepEqual(mergeSession(undefined, { id: 2 }), { id: 2 })
    })
})

describe('sendOnce (review M1: no double send when a message\'s badge is remounted)', () => {
    it('makes one request per key: a second caller gets the first request\'s answer', async () => {
        const sendOnce = createSendOnce()
        let calls = 0
        const send = () => { calls += 1; return new Promise((resolve) => setTimeout(() => resolve({ id: 7 }), 5)) }

        const [first, second] = await Promise.all([sendOnce('sending-1', send), sendOnce('sending-1', send)])
        const later = await sendOnce('sending-1', send)

        assert.equal(calls, 1)
        assert.deepEqual(first, { id: 7 })
        assert.equal(second, first)
        assert.equal(later, first)
    })

    it('forgets a failed send, so trying again sends again', async () => {
        const sendOnce = createSendOnce()
        let calls = 0
        const failing = () => { calls += 1; return Promise.reject(new Error('offline')) }

        await assert.rejects(sendOnce('sending-1', failing), /offline/)
        await assert.rejects(sendOnce('sending-1', failing), /offline/)
        assert.equal(calls, 2)
        assert.deepEqual(await sendOnce('sending-1', () => Promise.resolve('ok')), 'ok')
    })

    it('always sends a message without a key', async () => {
        const sendOnce = createSendOnce()
        let calls = 0
        const send = () => { calls += 1; return Promise.resolve(calls) }

        await sendOnce(undefined, send)
        await sendOnce('', send)
        assert.equal(calls, 2)
    })
})

describe('send keys across chats (review: a key reused after visiting another chat was never posted)', () => {
    it('two chats each sending their first message get different keys, and both are posted', async () => {
        const sendOnce = createSendOnce()
        const posted = []
        // What each TherapyComponent does for its first message: a fresh component, a fresh key.
        const firstMessageOf = (chat) => {
            const key = newSendKey()
            return sendOnce(key, () => { posted.push(chat); return Promise.resolve({ chat }) })
        }

        const first = await firstMessageOf('chat A')
        const second = await firstMessageOf('chat B')

        assert.deepEqual(posted, ['chat A', 'chat B'])
        assert.deepEqual(first, { chat: 'chat A' })
        assert.deepEqual(second, { chat: 'chat B' })
    })

    it('keys are never repeated in a page load', () => {
        const keys = new Set(Array.from({ length: 50 }, () => newSendKey()))

        assert.equal(keys.size, 50)
    })

    it('forgets a sent message once its answer is used, so nothing piles up', async () => {
        const sendOnce = createSendOnce()

        await sendOnce('sending-x', () => Promise.resolve({ id: 1 }))
        assert.equal(sendOnce.size(), 1)
        sendOnce.forget('sending-x')
        assert.equal(sendOnce.size(), 0)
    })
})
