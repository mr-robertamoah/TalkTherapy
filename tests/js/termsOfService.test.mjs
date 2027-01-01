// SCRUM-586: source checks for the Terms of service -- links and wiring a page test can't see without a browser.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { groupsForPage } from '../../resources/js/Support/localeMessages.js'

const ROOT = new URL('../../', import.meta.url).pathname
const read = (path) => readFileSync(ROOT + path, 'utf8')

describe('Terms of service links (SCRUM-586)', () => {
    const footer = read('resources/js/Components/Footer.vue')

    it('the full footer links to the terms', () => {
        assert.match(footer, /<Link :href="route\('terms'\)"[^>]*>\{\{ t\('layout\.footer\.terms'\) \}\}<\/Link>/)
    })

    it('every compact footer lists the terms beside Privacy', () => {
        for (const variant of ['guest', 'suspended', 'admin']) {
            assert.match(footer, new RegExp(`${variant}: \\[[^\\]]*privacy, terms`), variant)
        }
    })

    it('a full-height chat page offers the terms in its account menu', () => {
        assert.match(read('resources/js/Layouts/AuthenticatedLayout.vue'), /key: "terms", href: route\("terms"\)/)
    })
})

describe('agreeing to the terms (SCRUM-586)', () => {
    it('both sign-up forms send the required tick box', () => {
        for (const page of ['Register', 'GoogleFinishSignUp']) {
            const source = read(`resources/js/Pages/Auth/${page}.vue`)
            assert.match(source, /terms: false/, page)
            assert.match(source, /<TermsAgreementCheckbox v-model="form\.terms"[^>]*:error="form\.errors\.terms"/, page)
        }
    })

    it('the tick box links to both policies in a new tab, and is required', () => {
        const box = read('resources/js/Components/TermsAgreementCheckbox.vue')
        assert.match(box, /route\('terms'\)" target="_blank" rel="noopener"/)
        assert.match(box, /route\('privacy'\)" target="_blank" rel="noopener"/)
        assert.match(box, /\brequired\b/)
    })

    it('an account that has not agreed gets the restricted layout, as a suspended one does', () => {
        assert.match(read('resources/js/Layouts/AuthenticatedLayout.vue'), /restricted = computed\(\(\) => !!page\.props\.auth\?\.suspended \|\| !!page\.props\.auth\?\.termsPending\)/)
    })

    it('a refused API call moves the page to the question, on the path routes/web.php gives it', () => {
        assert.match(read('routes/web.php'), /Route::get\('\/terms\/accept'/)
        assert.match(read('resources/js/bootstrap.js'), /code === 'terms_not_accepted' && window\.location\.pathname !== '\/terms\/accept'\) \{\s*window\.location\.assign\('\/terms\/accept'\)/)
    })
})

describe('the Terms page (SCRUM-586)', () => {
    const terms = read('resources/js/Pages/Terms.vue')

    it('loads the legal lines with the page', () => {
        assert.deepEqual(groupsForPage('Terms'), ['legal'])
    })

    it('says it is not an emergency service in the safety group\'s own words', () => {
        assert.match(terms, /<LocalizedText k="safety\.help_now\.not_emergency_service" \/>/)
    })

    it('has exactly one <h1>, the draft notice, and an anchor for each section it links to', () => {
        assert.equal((terms.match(/<LocalizedText as="h1"/g) ?? []).length, 1)
        assert.match(terms, /k="legal\.terms\.draft_notice"/)
        const anchors = [...terms.matchAll(/<a href="#([\w-]+)"/g)].map((match) => match[1])
        assert.ok(anchors.length > 10)
        for (const id of anchors) assert.match(terms, new RegExp(`<section[^>]* id="${id}"`), id)
    })
})

describe('not agreeing (SCRUM-586 review)', () => {
    const accept = read('resources/js/Pages/AcceptTerms.vue')

    it('offers a copy of your data and closing the account, on the agreement page itself', () => {
        assert.match(accept, /<Link :href="route\('profile\.your-data'\)"/)
        assert.match(accept, /<DeleteUserForm\b/)
    })

    it('names the help-now button by its own label, never a copy of it', () => {
        assert.match(accept, /t\('auth_pages\.accept_terms\.meanwhile', \{ button: t\('safety\.help_now\.button'\) \}\)/)
        assert.match(read('resources/js/Pages/Terms.vue'), /k="legal\.terms\.service\.help_now" :replacements="\{ button: t\('safety\.help_now\.button'\) \}"/)
    })
})
