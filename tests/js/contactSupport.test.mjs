// SCRUM-583 (SCRUM-560 M5): "Contact support" links (resources/js/Support/contactSupport.js) and the footers.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import {
    asksToContactSupport,
    isContactSupportMessage,
    noteContactSupport,
    noteIfContactSupport,
    pageContext,
    supportUrl,
} from '../../resources/js/Support/contactSupport.js'

const ROOT = new URL('../../', import.meta.url).pathname
const read = (path) => readFileSync(ROOT + path, 'utf8')

describe('supportUrl', () => {
    it('points at the form, with only a type and positive ids', () => {
        assert.equal(supportUrl(), '/support#contact')
        assert.equal(supportUrl({ topic: 'HELP', therapy: 12, session: '7' }), '/support?topic=HELP&therapy=12&session=7#contact')
        assert.equal(supportUrl({ group: 3 }), '/support?group=3#contact')
        assert.equal(supportUrl({ topic: 'help&x=1', therapy: -1, session: 'abc', group: 1.5 }), '/support#contact')
    })
})

describe('pageContext', () => {
    it('is the therapy or group page on screen, never a preview or another page', () => {
        assert.deepEqual(pageContext({ component: 'Therapy/Index', props: { therapy: { id: 4 } } }), { therapy: 4 })
        assert.deepEqual(pageContext({ component: 'GroupTherapy/Index', props: { therapy: { id: 9 } } }), { group: 9 })
        assert.deepEqual(pageContext({ component: 'Therapy/Index', props: { therapy: { id: 4 }, preview: true } }), {})
        assert.deepEqual(pageContext({ component: 'Home', props: { therapy: { id: 4 } } }), {})
        assert.deepEqual(pageContext(undefined), {})
    })
})

describe('noting refusals that ask to contact support', () => {
    it('notes only a contact_support code\'s message', () => {
        noteIfContactSupport({ code: 'guardian_required', message: 'Paused.' })
        noteIfContactSupport({ code: 'contact_support', message: 'Please contact support.' })
        noteIfContactSupport(undefined)

        assert.equal(asksToContactSupport({ code: 'contact_support' }), true)
        assert.equal(isContactSupportMessage('Please contact support.'), true)
        assert.equal(isContactSupportMessage('Paused.'), false)
        assert.equal(isContactSupportMessage(undefined), false)
    })

    it('keeps a bounded list, newest last', () => {
        noteContactSupport('first')
        for (let i = 0; i < 25; i++) noteContactSupport(`other ${i}`)

        assert.equal(isContactSupportMessage('first'), false)
        assert.equal(isContactSupportMessage('other 24'), true)
    })
})

describe('footers (SCRUM-583)', () => {
    it('link nowhere no more, and reach the support page', () => {
        for (const file of ['resources/js/Components/Footer.vue', 'resources/js/Layouts/GuestLayout.vue']) {
            const source = read(file)
            assert.doesNotMatch(source, /href="#"/, file)
            assert.match(source, /route\('support'\)/, file)
        }
    })

    it('the guest layout offers the Contact us dialog too', () => {
        assert.match(read('resources/js/Layouts/GuestLayout.vue'), /<ContactUsModal/)
    })
})
