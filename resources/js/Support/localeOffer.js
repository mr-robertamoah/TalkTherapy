// SCRUM-485 (TT-9.3g): the one-time offer to switch to the browser's language -- when it's shown, and remembering that
// this device answered. Pure functions (cookies passed in), so tests/js/localeOffer.test.mjs runs them in Node.
//
// The server only suggests a language when nothing has been chosen (a guest with no tt_locale cookie, or an account
// with no saved language) and the browser's first language is an enabled non-English one (SetLocale), and words the
// offer in that language (`localeOffer`, Locales::offer()). Answering either way sets tt_locale_offer, so this device is
// never asked again -- a separate cookie from tt_locale, which signing out forgets; this one survives sign-out.
// "Keep English" saves nothing else: no language on the account, no tt_locale.
//
// tt_locale_offer is client-only: written here, never encrypted (it isn't in EncryptCookies::$except, so the server
// can't read it anyway) -- the server must never decide anything on it.

export const OFFER_COOKIE = 'tt_locale_offer'

// Whether there is a language to choose: more than one enabled. While English is the only one, the setting, the
// footer switcher and the offer all stay hidden.
export function hasLocaleChoice(supportedLocales) {
    return Array.isArray(supportedLocales) && supportedLocales.length > 1
}

// A year, like tt_locale. Seconds.
const OFFER_COOKIE_MAX_AGE = 60 * 60 * 24 * 365

// Never on the urgent-help pages: someone reaching for help mustn't be interrupted by a language question.
// `help.*` is the quick help chat (Help/Chat); `administrator.help_requests` is the urgent-help queue.
export const NO_OFFER_ROUTES = ['administrator.help_requests']
export const NO_OFFER_ROUTE_PREFIXES = ['help.']

export function isNoOfferRoute(routeName) {
    if (typeof routeName !== 'string') return false

    return NO_OFFER_ROUTES.includes(routeName) || NO_OFFER_ROUTE_PREFIXES.some((prefix) => routeName.startsWith(prefix))
}

// Whether this device has answered the offer, from a `document.cookie` string.
export function hasAnswered(cookies) {
    return String(cookies ?? '').split(';').some((pair) => pair.trim().startsWith(`${OFFER_COOKIE}=`))
}

// The cookie to write once answered (assign it to document.cookie). Secure on https, like the app's own cookies.
export function answeredCookie({ secure = false } = {}) {
    return `${OFFER_COOKIE}=1; Max-Age=${OFFER_COOKIE_MAX_AGE}; Path=/; SameSite=Lax${secure ? '; Secure' : ''}`
}

// The cookie that undoes it (a switch that couldn't be saved leaves the question open).
export function unansweredCookie() {
    return `${OFFER_COOKIE}=; Max-Age=0; Path=/; SameSite=Lax`
}

// Show the offer only when: the server suggested a language and worded the offer for it; that language is enabled,
// isn't English, and more than one language is on offer; this device hasn't answered; and this isn't an urgent-help
// page.
export function shouldOfferLocale({ suggestedLocale, supportedLocales, offer, answered, routeName }) {
    if (!suggestedLocale || suggestedLocale === 'en' || answered) return false
    if (!hasLocaleChoice(supportedLocales)) return false
    if (!supportedLocales.some((option) => option?.code === suggestedLocale)) return false
    if (!offer || offer.locale !== suggestedLocale) return false

    return !isNoOfferRoute(routeName)
}
