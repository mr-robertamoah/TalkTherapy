// SCRUM-527: a Laravel paginator's `links` as plain items for <Pagination> -- no HTML. Laravel always puts its
// "previous" link first and "next" last (labels from lang/en/pagination.php, HTML entities like "&laquo; Previous"),
// so they are told apart by position and named by the component in the reader's language; a page's label is its
// number; "..." is a gap. Any other label is decoded from the few entities Laravel uses and shown as text, never HTML.

const ENTITIES = { '&laquo;': '«', '&raquo;': '»', '&hellip;': '…', '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&#039;': "'", '&nbsp;': ' ' }

export function decodeLabel(label) {
    return String(label ?? '')
        .replace(/&(laquo|raquo|hellip|amp|lt|gt|quot|#039|nbsp);/g, (entity) => ENTITIES[entity] ?? entity)
        .trim()
}

// [{ key, kind: 'previous' | 'next' | 'page' | 'gap', label, page, url, active }]
export function paginationItems(links) {
    if (!Array.isArray(links) || links.length === 0) return []

    const last = links.length - 1

    return links.map((link, index) => {
        const label = decodeLabel(link?.label)
        const url = link?.url || null
        const active = !!link?.active

        if (index === 0 && links.length > 1) return { key: 'previous', kind: 'previous', label, page: null, url, active: false }
        if (index === last && links.length > 1) return { key: 'next', kind: 'next', label, page: null, url, active: false }
        if (/^\d+$/.test(label)) return { key: `page-${label}`, kind: 'page', label, page: Number(label), url, active }
        if (label === '...' || label === '…') return { key: `gap-${index}`, kind: 'gap', label: '…', page: null, url: null, active: false }

        return { key: `link-${index}`, kind: 'page', label, page: null, url, active }
    })
}
