// SCRUM-622: Support/wardPayables.js -- the Guardian Hub's pay cards. Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { payRouteFor, refusalIsLasting, wardPayableView, wardPayableViews } from '../../resources/js/Support/wardPayables.js'

describe('payRouteFor', () => {
    it('maps each subject to its transactions.initiate route', () => {
        assert.equal(payRouteFor({ subject: 'therapy' }), 'transactions.initiate.therapy')
        assert.equal(payRouteFor({ subject: 'group_therapy' }), 'transactions.initiate.group_therapy')
        assert.equal(payRouteFor({ subject: 'session' }), 'transactions.initiate.session')
    })

    it('has no route for anything else', () => {
        assert.equal(payRouteFor({ subject: 'organization' }), null)
        assert.equal(payRouteFor({ subject: 'toString' }), null)
        assert.equal(payRouteFor(null), null)
    })
})

describe('wardPayableView', () => {
    it('a 1:1 therapy paid per therapy', () => {
        assert.deepEqual(wardPayableView({
            key: 'therapy-4', subject: 'therapy', id: 4, kind: 'individual', per: 'therapy', label: 'Therapy', amount: 15000, currency: 'GHS', startsAt: null, inPerson: null,
        }), {
            key: 'therapy-4', route: 'transactions.initiate.therapy', id: 4, label: 'Therapy', name: null, title: 'Therapy', kind: 'individual', per: 'therapy',
            amount: { minor: 15000, currency: 'GHS' }, session: null,
        })
    })

    it('a group session: its date and whether it is in person', () => {
        const view = wardPayableView({
            subject: 'session', id: 9, kind: 'group', per: 'session', label: 'Group therapy (started 1 Jan 2027)', amount: 5000, currency: 'GHS', startsAt: '2027-01-05T14:00:00+00:00', inPerson: true,
        })

        assert.equal(view.key, 'session-9')
        assert.equal(view.route, 'transactions.initiate.session')
        assert.equal(view.kind, 'group')
        assert.equal(view.per, 'session')
        assert.deepEqual(view.session, { startsAt: '2027-01-05T14:00:00+00:00', inPerson: true })
    })

    it('a group is titled by its own name, with its label kept (SCRUM-623)', () => {
        const view = wardPayableView({ subject: 'group_therapy', id: 3, kind: 'group', per: 'therapy', label: 'Group therapy (started 1 Jan 2027)', name: 'Teen Circle' })

        assert.equal(view.title, 'Teen Circle')
        assert.equal(view.name, 'Teen Circle')
        assert.equal(view.label, 'Group therapy (started 1 Jan 2027)')
    })

    it('no amount without a currency', () => {
        assert.equal(wardPayableView({ subject: 'therapy', id: 1, amount: 100, currency: null }).amount, null)
    })

    it('leaves out a row it cannot pay for', () => {
        assert.equal(wardPayableView({ subject: 'nope', id: 1 }), null)
        assert.equal(wardPayableView({ subject: 'therapy' }), null)
        assert.deepEqual(wardPayableViews([{ subject: 'nope', id: 1 }, { subject: 'therapy', id: 2 }]).map((v) => v.id), [2])
        assert.deepEqual(wardPayableViews(undefined), [])
    })
})

describe('refusalIsLasting', () => {
    it('reloads the list on a refusal that stays', () => {
        for (const status of [403, 404, 422]) assert.equal(refusalIsLasting(status), true)
    })

    it('not on one that passes, a server error or no answer', () => {
        for (const status of [409, 429, 500, 502, null, undefined]) assert.equal(refusalIsLasting(status), false)
    })
})
