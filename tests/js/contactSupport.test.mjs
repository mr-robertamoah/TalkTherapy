// SCRUM-583 (SCRUM-560 M5): "Contact support" links (resources/js/Support/contactSupport.js) and the footers.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { asksToContactSupport, pageContext, supportUrl } from '../../resources/js/Support/contactSupport.js'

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

describe('refusals that ask to contact support', () => {
    it('are told apart by their code alone', () => {
        assert.equal(asksToContactSupport('contact_support'), true)
        for (const code of ['guardian_required', null, undefined, '', 'CONTACT_SUPPORT']) assert.equal(asksToContactSupport(code), false)
    })

    // Each place that shows one of the four marked refusals (AppException::withContactSupport) passes its code on.
    it('every place that shows a marked refusal passes its code to a "Contact support" link', () => {
        const wiring = {
            // Ending or deleting a therapy (a session awaiting its end): Inertia errors.alertCode -> ConfirmDialog.
            'resources/js/Pages/UnifiedTherapy.vue': [/therapyDialogErrorCode\.value = errors\?\.alertCode/, /:error-code="therapyDialogErrorCode"/],
            'resources/js/Components/ConfirmDialog.vue': [/<ContactSupportLink/, /asksToContactSupport\(errorCode\)/],
            // Too many safety flags: the JSON body's code.
            'resources/js/Components/Safety/SafetyFlagModal.vue': [/errorCode\.value = err\.response\?\.data\?\.code/, /<ContactSupportLink v-if="asksToContactSupport\(errorCode\)"/],
            // Too many payout account checks: an organisation's (inline) and a counsellor's (Alert).
            'resources/js/Pages/Organization/Partials/PayoutAccountSection.vue': [/asksToContactSupport\(form\.errors\.alertCode\)/],
            'resources/js/Components/UpdateCounsellorPayoutDestination.vue': [/code: errors\.alertCode/, /:code="alertData\.code"/],
            // An organisation charge that couldn't be worked out: usePayment's error carries the code.
            'resources/js/Composables/usePayment.js': [/failure\.code = err\.response\?\.data\?\.code/],
            'resources/js/Components/PaymentRequiredBanner.vue': [/errorCode\.value = err\.code/, /<ContactSupportLink v-if="asksToContactSupport\(errorCode\)"/],
            'resources/js/Components/TherapyPaymentDetails.vue': [/code: err\.code/, /:code="alertData\.code"/],
            // A failed page visit: the layout's failureAlertCode.
            'resources/js/Layouts/AuthenticatedLayout.vue': [/code: page\.props\.failureAlertCode/, /:code="alertData\.code"/],
            'resources/js/Components/Alert.vue': [/asksToContactSupport\(props\.code\)/, /<ContactSupportLink/],
        }

        for (const [file, patterns] of Object.entries(wiring)) {
            const source = read(file)
            for (const pattern of patterns) assert.match(source, pattern, file)
        }
    })
})

describe('footers (SCRUM-583)', () => {
    it('link nowhere no more, and reach the support page', () => {
        // SCRUM-590: the guest layout renders the shared footer (its 'guest' variant links to the support page).
        for (const file of ['resources/js/Components/Footer.vue', 'resources/js/Layouts/GuestLayout.vue']) {
            assert.doesNotMatch(read(file), /href="#"/, file)
        }
        assert.match(read('resources/js/Components/Footer.vue'), /route\('support'\)/)
        assert.match(read('resources/js/Layouts/GuestLayout.vue'), /<Footer variant="guest"/)
    })

    it('the guest layout offers the Contact us dialog too', () => {
        assert.match(read('resources/js/Layouts/GuestLayout.vue'), /<ContactUsModal/)
    })
})
