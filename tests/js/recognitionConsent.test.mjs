// TT-7.11f/SCRUM-476: resources/js/Support/recognitionConsent.js -- run with `npm run test:js`.
// SCRUM-484 (TT-9.3f): the wording moved to lang/en/counsellors.php (`counsellors.recognition.*`); its English lines are
// checked here against the same sentences the helpers used to build, through the build's own parser.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { join } from 'node:path'
import { init_loader, parseAll } from 'laravel-vue-i18n/loader'
import { replaceOnce } from '../../resources/js/Support/localeMessages.js'
import { consentActions, consentSummary } from '../../resources/js/Support/recognitionConsent.js'

const keys = (recognition) => consentActions(recognition).map((action) => action.key)

function englishLines() {
    init_loader()

    return parseAll(join(new URL('../../', import.meta.url).pathname, 'lang')).find(({ name }) => name === 'php_en.json').translations
}

const en = englishLines()
const line = (key, replacements) => replaceOnce(en[`counsellors.recognition.${key}`], replacements)

describe('the badge', () => {
    it('names the month', () => {
        assert.equal(line('badge_month', { month: 'November 2026' }), 'Counsellor of the month, November 2026')
        assert.equal(line('badge'), 'Counsellor of the month')
    })
})

describe('consent actions', () => {
    it('answers a pending recognition through its request', () => {
        const actions = consentActions({ id: 1, consent: 'pending', consentRequestId: 9 })
        assert.deepEqual(actions.map((action) => [action.key, action.kind, action.value]), [
            ['accept', 'respond', 'accepted'],
            ['decline', 'respond', 'rejected'],
        ])
    })

    it('withdraws a pending one whose request is gone', () => {
        assert.deepEqual(keys({ consent: 'pending', consentRequestId: null }), ['withdraw'])
    })

    it('withdraws an accepted one and restores a declined or withdrawn one', () => {
        assert.deepEqual(keys({ consent: 'accepted' }), ['withdraw'])
        assert.equal(consentActions({ consent: 'accepted' })[0].value, 'withdraw')
        assert.deepEqual(keys({ consent: 'declined' }), ['restore'])
        assert.deepEqual(keys({ consent: 'withdrawn' }), ['restore'])
        assert.equal(consentActions({ consent: 'withdrawn' })[0].kind, 'consent')
    })

    it('offers nothing for anything else', () => {
        assert.deepEqual(keys({ consent: null }), [])
        assert.deepEqual(keys(null), [])
    })

    it('names each button\'s line, worded as before', () => {
        const wording = (recognition) => consentActions(recognition).map((action) => en[`counsellors.recognition.consent.action.${action.wording}`])
        assert.deepEqual(wording({ consent: 'pending', consentRequestId: 9 }), ['Agree to be featured', 'Don\'t feature me'])
        assert.deepEqual(wording({ consent: 'pending', consentRequestId: null }), ['Don\'t feature me'])
        assert.deepEqual(wording({ consent: 'accepted' }), ['Stop featuring me'])
        assert.deepEqual(wording({ consent: 'declined' }), ['Feature me'])
    })
})

describe('texts', () => {
    it('describes each state and each change', () => {
        for (const consent of ['pending', 'accepted', 'declined', 'withdrawn']) {
            assert.ok(line(`consent.state.${consent}`).length > 0, consent)
        }
        assert.match(line('consent.done.restore'), /featured again/)
        assert.equal(line('consent.done.saved'), 'Saved.')
        assert.match(line('consent.state.accepted'), /verified and in good standing/)
    })

    it('names the month on each button for screen readers', () => {
        assert.equal(line('consent.action_for_month', { action: line('consent.action.stop'), month: 'October 2026' }), 'Stop featuring me for October 2026')
    })

    it('summarises each state for Your Data', () => {
        assert.equal(consentSummary('accepted'), 'you agreed to be featured')
        assert.equal(consentSummary('withdrawn'), 'you stopped being featured')
        assert.equal(consentSummary('nonsense'), '')
    })
})
