// SCRUM-613: the chat's session picker and topic filter (Components/TherapyComponent.vue) -- which session it opens
// on, how the picker groups sessions, which topics the filter offers, and the message lists it keeps per session and
// per topic. Pure, so `npm run test:js` covers it (tests/js/chatFilter.test.mjs).

// A session the viewer may read that has messages (the server's hasMessages; a gated one never says).
export const hasReadableMessages = (session) => !!session?.hasMessages && !session?.contentGated

// The session the chat opens on when none is running: the first with messages, in the list's own order (the server
// sends it with messages first, newest first -- `messagesFirst`). Null when none has any.
export function defaultSession(sessions = []) {
    return sessions.find(hasReadableMessages) ?? null
}

// The picker's two groups, each in the list's order: sessions with messages, then the rest.
export function pickerGroups(sessions = []) {
    return {
        withMessages: sessions.filter(hasReadableMessages),
        withoutMessages: sessions.filter((session) => !hasReadableMessages(session)),
    }
}

// Topic names by id, from any number of lists of {id, name} (a session's topics, the therapy's topics, the current
// topic). A later list never replaces a name an earlier one gave.
export function topicNames(...lists) {
    const names = {}

    for (const list of lists) {
        for (const topic of [list ?? []].flat()) {
            if (topic?.id != null && topic.name && names[topic.id] === undefined) names[topic.id] = topic.name
        }
    }

    return names
}

// The topics the filter offers: each topic some message in view has, once, in the order first seen. A topic with no
// known name is named `fallback`. The chat's "current topic" markers (entries with a `name`) are not messages.
export function topicsInView(messages = [], names = {}, fallback = '') {
    const seen = new Map()

    for (const message of messages) {
        const id = message?.name ? null : message?.topicId
        if (id == null || id === '' || seen.has(String(id))) continue
        seen.set(String(id), { id, name: names[id] ?? fallback })
    }

    return [...seen.values()]
}

// One session's (or topic's) cached messages, newest first. `page` is the next page to ask for (0: none left), and
// `loaded` whether the first page has come back.
export function ensureEntry(cache, key) {
    if (!cache[key]) cache[key] = { data: [], page: 1, loaded: false }

    return cache[key]
}

const isSameMessage = (a, b) => !a?.name && a?.id != null && a.id == b?.id

// Adds a message to the front of `key`'s list, making the list if it isn't there yet (the crash this fixes: a message
// sent after setting a current topic went into a list that had never been made). A message already listed is left
// alone. Returns whether it was added.
export function prependMessage(cache, key, message) {
    if (!message || key == null) return false

    const entry = ensureEntry(cache, key)
    if (message.id != null && entry.data.some((m) => isSameMessage(m, message))) return false

    entry.data = [{ ...message }, ...entry.data]

    return true
}

// Replaces the message with `message`'s id in `list` (in place), keeping the key it was sent under. A message not in
// the list changes nothing.
export function replaceMessage(list, message) {
    const idx = (list ?? []).findIndex((m) => isSameMessage(m, message))
    if (idx === -1) return false

    const clientKey = list[idx].clientKey
    list.splice(idx, 1, clientKey ? { ...message, clientKey } : { ...message })

    return true
}

// A message sent here, back from the server: replaces the copy sent under `clientKey` in `list` (in place), keeping the
// key. Found by its key, not its place (review L3) -- the list may have changed while it was on its way.
export function replaceSent(list, clientKey, message) {
    if (!clientKey) return false

    const idx = (list ?? []).findIndex((m) => m?.clientKey === clientKey)
    if (idx === -1) return false

    list.splice(idx, 1, { ...message, clientKey })

    return true
}

// A session's updated copy (status, name, ...) over the listed one: what only the list knows (hasMessages) stays.
export function mergeSession(listed, updated) {
    return { ...(listed ?? {}), ...updated }
}

// After a page of messages comes back: the next page to ask for, or 0 when there is none.
export function nextPage(entry, hasNext) {
    return hasNext ? entry.page + 1 : 0
}
