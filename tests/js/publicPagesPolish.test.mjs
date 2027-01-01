// SCRUM-528: source checks for the public pages -- things a page test can't see (headings, motion) without a browser.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const ROOT = new URL('../../', import.meta.url).pathname
const read = (path) => readFileSync(ROOT + path, 'utf8')

const AUTH_PAGES = ['Login', 'Register', 'ForgotPassword', 'ResetPassword', 'VerifyEmail', 'ConfirmPassword']

describe('auth pages (SCRUM-528)', () => {
    for (const name of AUTH_PAGES) {
        it(`${name} has exactly one <h1>`, () => {
            assert.equal((read(`resources/js/Pages/Auth/${name}.vue`).match(/<h1[\s>]/g) ?? []).length, 1)
        })
    }

    it('the guest layout links to the Privacy page', () => {
        // SCRUM-590: through the shared footer's 'guest' variant.
        assert.match(read('resources/js/Layouts/GuestLayout.vue'), /<Footer variant="guest"/)
        assert.match(read('resources/js/Components/Footer.vue'), /guest: \[[^\]]*privacy/)
    })
})

describe('About (SCRUM-528)', () => {
    const about = read('resources/js/Pages/About.vue')

    it('runs no endless animation', () => {
        assert.doesNotMatch(about, /\banimate-(bounce|pulse|spin|ping|float|spin-slow)(?![-\w])/)
        assert.doesNotMatch(about, /\binfinite\b/)
    })

    it('keeps its entrance animations behind prefers-reduced-motion', () => {
        const style = about.slice(about.indexOf('<style'))
        assert.match(style, /@media \(prefers-reduced-motion: no-preference\)/)
        assert.equal((style.match(/@keyframes/g) ?? []).length, (style.split('@media (prefers-reduced-motion: no-preference)')[1].match(/@keyframes/g) ?? []).length)
    })
})

describe('guest home (SCRUM-528)', () => {
    it('has an <h1> for signed-out visitors, with its words from lang/', () => {
        assert.match(read('resources/js/Pages/Home.vue'), /<h1[^>]*>\{\{ t\('guest\.home\.heading'\) \}\}<\/h1>/)
    })
})
