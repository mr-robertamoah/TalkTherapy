// SCRUM-523: source checks for the become-a-counsellor steps and chips -- things a page test can't see without a browser.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const ROOT = new URL('../../', import.meta.url).pathname
const read = (path) => readFileSync(ROOT + path, 'utf8')

describe('become-a-counsellor (SCRUM-523)', () => {
    it('no step needs a double-click', () => {
        assert.doesNotMatch(read('resources/js/Components/CounsellorCreationSteps.vue'), /dblclick/)
    })

    it('no chip hides the pointer', () => {
        for (const path of ['resources/js/Components/BecomeCounsellorButton.vue', 'resources/js/Pages/Profile/Counsellor/Show.vue']) {
            assert.doesNotMatch(read(path), /cursor-none/, path)
        }
    })
})
