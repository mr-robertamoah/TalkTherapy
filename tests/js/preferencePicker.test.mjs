// SCRUM-508: the one picker's rules (resources/js/Support/preferencePicker.js) -- choosing, the max (none, many, one),
// adding a new item, a fixed list's search, and what the "add one" dialog posts. Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
    PICKER_KINDS, addChoice, addOutcome, canCreate, createPayload, filterOptions, isFull, readLookupPage, sameIds, toggleChoice,
} from '../../resources/js/Support/preferencePicker.js'

const a = { id: 1, name: 'Anxiety' }
const b = { id: 2, name: 'Grief' }
const c = { id: 3, name: 'Sleep' }
const ids = (list) => list.map((item) => item.id)

describe('toggleChoice', () => {
    it('adds an item that isn\'t chosen, and takes off one that is', () => {
        assert.deepEqual(ids(toggleChoice([a], b)), [1, 2])
        assert.deepEqual(ids(toggleChoice([a, b], a)), [2])
    })

    it('with no max, never stops adding', () => {
        assert.deepEqual(ids(toggleChoice([a, b], c, null)), [1, 2, 3])
        assert.equal(isFull([a, b, c], null), false)
    })

    it('at the max, adds nothing more but still takes one off', () => {
        const chosen = [a, b]
        assert.equal(isFull(chosen, 2), true)
        assert.equal(toggleChoice(chosen, c, 2), chosen)
        assert.deepEqual(ids(toggleChoice(chosen, b, 2)), [1])
    })

    it('with a max of one, another replaces the chosen one', () => {
        assert.deepEqual(ids(toggleChoice([a], b, 1)), [2])
        assert.deepEqual(ids(toggleChoice([a], a, 1)), [])
    })

    it('never changes the list it was given', () => {
        const chosen = [a]
        toggleChoice(chosen, b)
        assert.deepEqual(ids(chosen), [1])
    })
})

describe('addChoice', () => {
    it('chooses a new item when there\'s room, and leaves a chosen one chosen', () => {
        assert.deepEqual(ids(addChoice([a], b, 5)), [1, 2])
        const chosen = [a]
        assert.equal(addChoice(chosen, a, 5), chosen)
    })

    it('leaves the choice alone when full, and swaps with a max of one', () => {
        const chosen = [a, b]
        assert.equal(addChoice(chosen, c, 2), chosen)
        assert.deepEqual(ids(addChoice([a], c, 1)), [3])
    })
})

describe('sameIds', () => {
    it('compares ids whatever the order', () => {
        assert.equal(sameIds([a, b], [b, a]), true)
        assert.equal(sameIds([a], [a, b]), false)
        assert.equal(sameIds([a, c], [a, b]), false)
        assert.equal(sameIds(), true)
    })
})

describe('filterOptions', () => {
    it('finds by part of the name, ignoring case and spaces around it', () => {
        assert.deepEqual(ids(filterOptions([a, b, c], '  gRi ')), [2])
        assert.deepEqual(ids(filterOptions([a, b, c], '')), [1, 2, 3])
        assert.deepEqual(filterOptions([a, b], 'nothing'), [])
    })
})

describe('createPayload', () => {
    it('sends the kind\'s own detail field', () => {
        assert.deepEqual(createPayload('cases', { name: ' Burnout ', detail: 'Work stress' }), { name: 'Burnout', description: 'Work stress' })
        assert.deepEqual(createPayload('languages', { name: 'Twi', detail: '' }), { name: 'Twi', about: '' })
        assert.deepEqual(createPayload('religions', { name: 'Faith' }), { name: 'Faith', about: '' })
        assert.deepEqual(createPayload('professions', { name: 'Psychologist' }), { name: 'Psychologist', description: '' })
    })

    it('says who added it only when told', () => {
        assert.deepEqual(
            createPayload('cases', { name: 'Burnout', addedby: { type: 'Counsellor', id: 7 } }),
            { name: 'Burnout', description: '', addedbyType: 'Counsellor', addedbyId: 7 },
        )
        assert.deepEqual(createPayload('cases', { name: 'Burnout', addedby: { type: 'Counsellor', id: undefined } }), { name: 'Burnout', description: '' })
    })
})

describe('PICKER_KINDS', () => {
    it('looks every kind up, and only cases, languages, religions and professions can be added', () => {
        for (const kind of Object.keys(PICKER_KINDS)) assert.ok(PICKER_KINDS[kind].lookupRoute, kind)
        assert.deepEqual(Object.keys(PICKER_KINDS).filter(canCreate), ['cases', 'languages', 'religions', 'professions'])
    })
})

describe('readLookupPage', () => {
    it('reads a paginated body and whether there is a next page', () => {
        assert.deepEqual(readLookupPage({ data: [a, b], links: { next: '/x?page=2' } }), { items: [a, b], hasMore: true })
        assert.deepEqual(readLookupPage({ data: [a], links: { next: null } }), { items: [a], hasMore: false })
        assert.deepEqual(readLookupPage({ data: [] }), { items: [], hasMore: false })
    })

    it('treats any other body as nothing to choose, not a failure', () => {
        for (const body of [[], '', null, undefined, {}, { data: null }]) {
            assert.deepEqual(readLookupPage(body), { items: [], hasMore: false })
        }
    })
})

describe('addOutcome', () => {
    it('says whether a new item ended up chosen', () => {
        assert.equal(addOutcome([a], addChoice([a], b, 5), b), 'chosen')
        assert.equal(addOutcome([a, b], addChoice([a, b], c, 2), c), 'full')
        assert.equal(addOutcome([a], addChoice([a], c, 1), c), 'chosen')
        assert.equal(addOutcome([a], addChoice([a], a, 5), a), 'already')
    })
})
