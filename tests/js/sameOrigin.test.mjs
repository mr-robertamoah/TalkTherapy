// Session-join fixes: resources/js/Support/sameOrigin.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { sameOrigin } from '../../resources/js/Support/sameOrigin.js'

const origin = 'https://talktherapy.test'

describe('sameOrigin', () => {
    it('follows links to this site, absolute or relative', () => {
        assert.equal(sameOrigin('https://talktherapy.test/therapies/4/chat', origin), true)
        assert.equal(sameOrigin('/group-therapies/2', origin), true)
    })

    it('never follows another site, another scheme or port, or nothing', () => {
        assert.equal(sameOrigin('https://evil.test/therapies/4', origin), false)
        assert.equal(sameOrigin('//evil.test/x', origin), false)
        assert.equal(sameOrigin('http://talktherapy.test/x', origin), false)
        assert.equal(sameOrigin('https://talktherapy.test:8443/x', origin), false)
        assert.equal(sameOrigin('javascript:alert(1)', origin), false)
        assert.equal(sameOrigin(null, origin), false)
        assert.equal(sameOrigin('/x', undefined), false)
    })
})
