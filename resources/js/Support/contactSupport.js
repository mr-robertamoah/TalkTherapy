// SCRUM-583 (SCRUM-560 M5): "Contact support" links -- to the /support page's form (#contact), saying what it is about.
// No imports, so the Node tests can load it. useContactSupport (Composables) is what components use.
//
// - supportUrl(): /support?topic=HELP&therapy=12#contact. The context comes from the page the person is on
//   (pageContext), never from an error: the server only keeps it if they take part in it (ResolveContactAboutAction).
// - A refusal that asks people to contact support carries code `contact_support` (AppException::withContactSupport) --
//   `code` in a JSON body, `errors.alertCode` after an Inertia visit, `failureAlertCode` for a failed page visit. Each
//   place that shows such a refusal passes its code on: ContactSupportLink.vue (or Alert.vue's `code`, ConfirmDialog's
//   `errorCode`) shows the link when asksToContactSupport(code).

export const CONTACT_SUPPORT_CODE = 'contact_support'
export const SUPPORT_PATH = '/support'

const CONTEXT_KEYS = ['therapy', 'group', 'session']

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

// Whether a refusal's code (a JSON body's `code`, an Inertia error bag's `alertCode`) asks to contact support.
export function asksToContactSupport(code) {
    return code === CONTACT_SUPPORT_CODE
}
