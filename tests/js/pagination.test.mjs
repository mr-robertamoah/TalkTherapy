// SCRUM-527: Support/pagination.js -- a Laravel paginator's links as plain items (no HTML) for <Pagination>.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { decodeLabel, paginationItems } from '../../resources/js/Support/pagination.js'

const LINKS = [
    { url: 'https://x.test/?page=1', label: '&laquo; Previous', active: false },
    { url: 'https://x.test/?page=1', label: '1', active: false },
    { url: 'https://x.test/?page=2', label: '2', active: true },
    { url: null, label: '...', active: false },
    { url: 'https://x.test/?page=9', label: '9', active: false },
    { url: 'https://x.test/?page=3', label: 'Next &raquo;', active: false },
]

describe('paginationItems', () => {
    it('tells previous and next apart by position, pages by number, and a gap', () => {
        const items = paginationItems(LINKS)

        assert.deepEqual(items.map((item) => item.kind), ['previous', 'page', 'page', 'gap', 'page', 'next'])
        assert.deepEqual(items.map((item) => item.page), [null, 1, 2, null, 9, null])
        assert.equal(items[2].active, true)
        assert.equal(items[3].url, null)
        assert.equal(items[3].label, '…')
    })

    it('never marks previous or next as the current page, and keeps a missing url as null', () => {
        const items = paginationItems([{ url: null, label: '&laquo; Previous', active: true }, { url: 'u', label: '1', active: true }, { url: '', label: 'Next &raquo;', active: true }])

        assert.equal(items[0].active, false)
        assert.equal(items[0].url, null)
        assert.equal(items[2].active, false)
        assert.equal(items[2].url, null)
    })

    it('gives unique keys and copes with nothing', () => {
        const keys = paginationItems(LINKS).map((item) => item.key)

        assert.equal(new Set(keys).size, keys.length)
        assert.deepEqual(paginationItems(undefined), [])
        assert.deepEqual(paginationItems([]), [])
    })
})

describe('decodeLabel', () => {
    it('decodes the entities Laravel uses into text, and leaves markup as text', () => {
        assert.equal(decodeLabel('&laquo; Previous'), '« Previous')
        assert.equal(decodeLabel('Next &raquo;'), 'Next »')
        assert.equal(decodeLabel('<img src=x onerror=alert(1)>'), '<img src=x onerror=alert(1)>')
        assert.equal(decodeLabel('&lt;b&gt;'), '<b>')
        assert.equal(decodeLabel(null), '')
    })
})
