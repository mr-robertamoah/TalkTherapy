// SCRUM-517: the create/edit forms' shared pieces -- an axios submit that behaves like useForm's own (field errors set on
// the form), and the therapy forms' checks and what locks once a session has been held.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { firstErrors, sendForm, VALIDATION_ALERT } from '../../resources/js/Support/formSubmit.js'
import { freeSessionIsPublic, lockedAfterFirstSession, therapyFormError } from '../../resources/js/Support/therapyForm.js'

// A stand-in for useForm(): just what sendForm() touches.
function fakeForm() {
    const form = {
        errors: { stale: 'old' },
        processing: false,
        processingSeen: null,
        clearErrors() { form.errors = {} },
        setError(errors) { form.errors = { ...form.errors, ...errors } },
    }

    return form
}

function httpError(status, data) {
    return Object.assign(new Error(`HTTP ${status}`), { response: { status, data } })
}

describe('firstErrors', () => {
    it("takes each field's first message", () => {
        assert.deepEqual(
            firstErrors({ paymentType: ['The payment type field is required.', 'second'], name: 'Already a string.' }),
            { paymentType: 'The payment type field is required.', name: 'Already a string.' },
        )
    })

    it('is empty for nothing, or for anything that is not field errors', () => {
        assert.deepEqual(firstErrors(undefined), {})
        assert.deepEqual(firstErrors(null), {})
        assert.deepEqual(firstErrors('oops'), {})
        assert.deepEqual(firstErrors({ name: [] }), {})
    })
})

describe('sendForm', () => {
    it('resolves the response, busy only while it runs, old errors cleared', async () => {
        const form = fakeForm()
        const result = await sendForm(form, async () => {
            form.processingSeen = form.processing
            return { data: { therapy: { id: 1 } } }
        })

        assert.equal(result.ok, true)
        assert.deepEqual(result.response.data.therapy, { id: 1 })
        assert.equal(form.processingSeen, true)
        assert.equal(form.processing, false)
        assert.deepEqual(form.errors, {})
    })

    it("sets a 422's field errors on the form, each under its own field", async () => {
        const form = fakeForm()
        const result = await sendForm(form, async () => {
            throw httpError(422, {
                message: 'The payment type field is required. (and 1 more error)',
                errors: { paymentType: ['The payment type field is required.'], sessionType: ['The session type field is required.'] },
            })
        })

        assert.equal(result.ok, false)
        assert.equal(result.invalid, true)
        assert.equal(form.errors.paymentType, 'The payment type field is required.')
        assert.equal(form.errors.sessionType, 'The session type field is required.')
        assert.equal(form.errors.stale, undefined)
        assert.equal(form.processing, false)
    })

    it("hands back a refusal's own message (a 422 with no field errors)", async () => {
        const form = fakeForm()
        const result = await sendForm(form, async () => {
            throw httpError(422, { message: 'You cannot update a therapy which has ended.' })
        })

        assert.equal(result.invalid, false)
        assert.equal(result.message, 'You cannot update a therapy which has ended.')
        assert.deepEqual(form.errors, {})
    })

    it('has no message for a network failure', async () => {
        const form = fakeForm()
        const result = await sendForm(form, async () => { throw new Error('Network Error') })

        assert.equal(result.ok, false)
        assert.equal(result.invalid, false)
        assert.equal(result.message, null)
    })

    it('exports the validation alert the forms show', () => {
        assert.match(VALIDATION_ALERT, /validation error/)
    })
})

describe('therapyFormError', () => {
    const valid = { name: 'Mine', paymentType: 'FREE', public: true, sessionType: 'ONCE', maxSessions: 1 }

    it('passes a valid form', () => {
        assert.equal(therapyFormError(valid), null)
        assert.equal(therapyFormError({ ...valid, paymentType: 'PAID', public: false, amount: 10, currency: 'GHS', per: 'PER_THERAPY' }), null)
    })

    it('needs a name', () => {
        assert.equal(therapyFormError({ ...valid, name: '' }), 'name')
    })

    it('needs amount, currency and per when paid', () => {
        assert.equal(therapyFormError({ ...valid, paymentType: 'PAID', amount: 10, currency: 'GHS', per: '' }), 'payment_details')
    })

    it('keeps a free therapy public', () => {
        assert.equal(therapyFormError({ ...valid, public: false }), 'free_public')
    })

    it('charges a paid one-session therapy per therapy', () => {
        assert.equal(therapyFormError({ ...valid, paymentType: 'PAID', amount: 10, currency: 'GHS', per: 'PER_SESSION' }), 'once_per_therapy')
    })

    it('needs at least two sessions for a periodic therapy', () => {
        assert.equal(therapyFormError({ ...valid, sessionType: 'PERIODIC', maxSessions: 1 }), 'periodic_max')
        assert.equal(therapyFormError({ ...valid, sessionType: 'PERIODIC', maxSessions: 2 }), null)
    })
})

describe('lockedAfterFirstSession', () => {
    it('locks session type, max sessions and payment details when editing after a held session', () => {
        assert.deepEqual(lockedAfterFirstSession({ editing: true, sessionsHeld: 1 }), {
            sessionType: true,
            maxSessions: true,
            paymentDetails: true,
        })
    })

    it('locks nothing before a session is held, or on create', () => {
        const open = { sessionType: false, maxSessions: false, paymentDetails: false }

        assert.deepEqual(lockedAfterFirstSession({ editing: true, sessionsHeld: 0 }), open)
        assert.deepEqual(lockedAfterFirstSession({ editing: false, sessionsHeld: 3 }), open)
    })

    it('SCRUM-592: locks only the payment details once someone has paid, before any session is held', () => {
        assert.deepEqual(lockedAfterFirstSession({ editing: true, sessionsHeld: 0, priceLocked: true }), {
            sessionType: false,
            maxSessions: false,
            paymentDetails: true,
        })
        assert.equal(lockedAfterFirstSession({ editing: false, sessionsHeld: 0, priceLocked: true }).paymentDetails, false)
    })
})

describe('freeSessionIsPublic', () => {
    it('SCRUM-592: warns only where a free session of a public therapy is actually open', () => {
        assert.equal(freeSessionIsPublic({ public: true, paymentData: { strictPaymentGate: false, per: 'PER_THERAPY' } }), true)
        assert.equal(freeSessionIsPublic({ public: true, paymentData: { strictPaymentGate: true, per: 'PER_SESSION' } }), true)
        assert.equal(freeSessionIsPublic({ public: true, paymentData: { strictPaymentGate: true, per: 'PER_THERAPY' } }), false)
        assert.equal(freeSessionIsPublic({ public: false, paymentData: {} }), false)
        assert.equal(freeSessionIsPublic(null), false)
    })
})
