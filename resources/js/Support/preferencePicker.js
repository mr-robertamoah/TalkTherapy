// SCRUM-508: the rules of the one picker (Components/PreferencePicker.vue) for attaching cases, languages, religions,
// professions, topics and sessions, and of its "add one that isn't listed" dialog (Components/AddPreferenceItemModal.vue).
// Free of Vue so the Node tests can run them.

// Where each kind is looked up (paginated { data, links.next }, searched by `name`) and, for the kinds anyone may add
// to, where a new one is created, the key the created item comes back under, and its optional detail field.
export const PICKER_KINDS = {
    cases: { lookupRoute: 'cases.get', createRoute: 'therapy-cases.create', response: 'case', detail: 'description' },
    languages: { lookupRoute: 'languages.get', createRoute: 'languages.create', response: 'language', detail: 'about' },
    religions: { lookupRoute: 'religions.get', createRoute: 'religions.create', response: 'religion', detail: 'about' },
    professions: { lookupRoute: 'professions.get', createRoute: 'professions.create', response: 'profession', detail: 'description' },
    // A therapy's own topics and sessions: looked up with { therapyId }, never added from the picker.
    topics: { lookupRoute: 'api.topics.get' },
    sessions: { lookupRoute: 'api.sessions.get' },
}

export const canCreate = (kind) => !!PICKER_KINDS[kind]?.createRoute

// No max (null) means as many as you like -- the server has no limit for that field.
export const isFull = (chosen, max) => max != null && chosen.length >= max

export const isChosen = (chosen, item) => chosen.some((one) => one.id === item.id)

// What's chosen after tapping `item`: a chosen one is removed; with a max of one, another replaces it; otherwise it's
// added while there's room.
export function toggleChoice(chosen, item, max = null) {
    if (isChosen(chosen, item)) return chosen.filter((one) => one.id !== item.id)
    if (max === 1) return [item]
    if (isFull(chosen, max)) return chosen

    return [...chosen, item]
}

// What's chosen after adding a new `item`: chosen too, unless it already is or there's no room (a max of one swaps).
export function addChoice(chosen, item, max = null) {
    if (isChosen(chosen, item)) return chosen

    return toggleChoice(chosen, item, max)
}

// The same items, whatever the order.
export const sameIds = (a = [], b = []) => a.length === b.length && a.every((item) => b.some((other) => other.id === item.id))

// A fixed list (e.g. a session's cases, from its therapy's) searched by name, ignoring case.
export function filterOptions(options, search) {
    const term = (search ?? '').trim().toLowerCase()
    if (!term) return options

    return options.filter((item) => (item.name ?? '').toLowerCase().includes(term))
}

// What the create route is sent. `addedby` ({ type, id }) only when it's given -- the server then records the
// counsellor (or user) as the one who added it, and refuses one that isn't the signed-in user's own.
export function createPayload(kind, { name, detail, addedby = null }) {
    const config = PICKER_KINDS[kind]
    const payload = { name: (name ?? '').trim(), [config.detail]: detail ?? '' }

    if (addedby?.type && addedby?.id) {
        payload.addedbyType = addedby.type
        payload.addedbyId = addedby.id
    }

    return payload
}
