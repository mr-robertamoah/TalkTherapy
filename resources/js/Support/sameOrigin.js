// Whether a link from the server points at this site -- only those are followed (security review: defence in depth, they
// are built server-side). Shared by the notification bell and the layout's pop-ups. Pure, so it runs in Node tests
// (tests/js/sameOrigin.test.mjs); `origin` defaults to the page's own.
export function sameOrigin(url, origin = globalThis.window?.location?.origin) {
    if (!url || !origin) return false

    try {
        return new URL(url, origin).origin === origin
    } catch {
        return false
    }
}
