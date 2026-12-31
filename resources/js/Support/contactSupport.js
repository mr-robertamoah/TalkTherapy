// SCRUM-583 (SCRUM-560 M5): "Contact support" links -- to the /support page's form (#contact), saying what it is about.
// No imports, so the Node tests can load it. useContactSupport (Composables) is what components use.
//
// - supportUrl(): /support?topic=HELP&therapy=12#contact. The context comes from the page the person is on
//   (pageContext), never from an error: the server only keeps it if they take part in it (ResolveContactAboutAction).
// - A refusal that asks people to contact support carries code `contact_support` (AppException::withContactSupport). The
//   axios interceptor (bootstrap.js) and the layout (a failed page visit) note its message here, and Alert.vue adds the
//   link beside any error showing a noted message -- so the many places that show `err.response.data.message` get the
//   link without each being changed.

export const CONTACT_SUPPORT_CODE = 'contact_support'
export const SUPPORT_PATH = '/support'

const CONTEXT_KEYS = ['therapy', 'group', 'session']
const MAX_NOTED = 20
const noted = new Set()

// A positive whole number (a page's id), else nothing.
function idOf(value) {
    const id = Number(value)

    return Number.isInteger(id) && id > 0 ? id : null
}

export function supportUrl({ topic = null, ...context } = {}) {
    const params = new URLSearchParams()

    if (typeof topic === 'string' && /^[A-Z]+$/.test(topic)) params.set('topic', topic)

    for (const key of CONTEXT_KEYS) {
        const id = idOf(context[key])
        if (id) params.set(key, String(id))
    }

    const query = params.toString()

    return `${SUPPORT_PATH}${query ? `?${query}` : ''}#contact`
}

// What the page on screen is about, from its Inertia page object ({ component, props }): a therapy's or a group's own
// page. A preview (someone looking at a therapy they aren't in) is about nothing of theirs.
export function pageContext(page) {
    const props = page?.props ?? {}
    if (props.preview) return {}

    const id = idOf(props.therapy?.id)
    if (!id) return {}

    if (page.component === 'Therapy/Index') return { therapy: id }
    if (page.component === 'GroupTherapy/Index') return { group: id }

    return {}
}

export function asksToContactSupport(data) {
    return data?.code === CONTACT_SUPPORT_CODE
}

// Notes a refusal's message (from a JSON body, or the layout's failed page visit) as one that asks to contact support.
export function noteContactSupport(message) {
    if (typeof message !== 'string' || !message) return

    noted.delete(message)
    noted.add(message)
    if (noted.size > MAX_NOTED) noted.delete(noted.values().next().value)
}

export function noteIfContactSupport(data) {
    if (asksToContactSupport(data)) noteContactSupport(data.message)
}

export function isContactSupportMessage(message) {
    return typeof message === 'string' && noted.has(message)
}
