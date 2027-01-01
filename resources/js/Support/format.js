// SCRUM-481 (TT-9.3c, SCRUM-53): one place that formats dates, numbers, money and "how long ago" in the interface
// language. Pure functions -- each takes the page's language as an optional last argument, { locale, supportedLocales }
// (the `locale` / `supportedLocales` Inertia props), so they run in Node tests without Inertia; components use
// useFormat() (resources/js/Composables/useFormat.js), which passes the current page's.
//
// English is shown exactly as before this existed: dates in the browser's own default (no locale argument), money as
// `GHS 50.00`, "how long ago" in date-fns' wording. Only another language changes anything.
import { formatDistance, parseISO } from 'date-fns'

// What a language whose Intl tag this browser can't format falls back to (Ghana's English) -- see the decision log.
export const FALLBACK_INTL_LOCALE = 'en-GH'

const DEFAULT_LOCALE = 'en'

const isEnglish = (locale) => !locale || locale === DEFAULT_LOCALE

// The Intl tag for the app's language: undefined for English (the browser's default, as today); the `intl` tag from
// config/locales.php (shared on each supportedLocales entry -- Twi is `tw` to the app, `ak` to Intl) for any other, if
// every Intl API used here can format it; otherwise en-GH.
// Checked once per tag (code review): every format call in another language would otherwise repeat the checks.
// SCRUM-486: Twi is the case this is for -- many browsers' Intl has no `ak`, and then Twi pages show en-GH dates
// (tests/js/twiDateFallback.test.mjs).
const resolvedTags = new Map()

export function intlLocale({ locale, supportedLocales = [] } = {}) {
    if (isEnglish(locale)) return undefined

    const tag = supportedLocales.find((entry) => entry.code === locale)?.intl ?? locale
    if (!resolvedTags.has(tag)) resolvedTags.set(tag, resolveTag(tag))

    return resolvedTags.get(tag)
}

function resolveTag(tag) {
    // A browser without Intl.RelativeTimeFormat makes this throw too, so it falls back as well.
    const apis = [Intl.DateTimeFormat, Intl.NumberFormat, Intl.RelativeTimeFormat]

    try {
        return apis.every((api) => api.supportedLocalesOf([tag]).length > 0) ? tag : FALLBACK_INTL_LOCALE
    } catch {
        // supportedLocalesOf throws on a malformed tag.
        return FALLBACK_INTL_LOCALE
    }
}

// `new Date(value)` as the pages always did (a bare `2026-05-01` is UTC midnight); formatRelative parses strings with
// date-fns' parseISO, as useLocalDateTime's toDiffForHumans did.
function toDate(value, parse = (v) => new Date(v)) {
    if (value == null || value === '') return null
    const date = typeof value === 'string' ? parse(value) : new Date(value)

    return Number.isNaN(date.getTime()) ? null : date
}

// Date.toLocaleDateString's equivalent; '' when there's no (valid) date.
export function formatDate(value, options = undefined, language = {}) {
    return toDate(value)?.toLocaleDateString(intlLocale(language), options) ?? ''
}

// Date.toLocaleString's equivalent (date and time); '' when there's no (valid) date.
export function formatDateTime(value, options = undefined, language = {}) {
    return toDate(value)?.toLocaleString(intlLocale(language), options) ?? ''
}

// SCRUM-484: Date.toDateString's equivalent ("Mon Nov 30 2026") -- in English exactly that (toDateString ignores the
// locale, so it is the same in every browser); in another language the same parts in that language's own order and
// words. '' when there's no (valid) date.
export function formatDateString(value, language = {}) {
    const date = toDate(value)
    if (!date) return ''
    if (isEnglish(language.locale)) return date.toDateString()

    return date.toLocaleDateString(intlLocale(language), { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric' })
}

// SCRUM-525: Date.toLocaleTimeString's equivalent; '' when there's no (valid) date.
export function formatTime(value, options = undefined, language = {}) {
    return toDate(value)?.toLocaleTimeString(intlLocale(language), options) ?? ''
}

// Number.toLocaleString's equivalent; '' when there's no number (like the date helpers).
export function formatNumber(value, options = undefined, language = {}) {
    if (value == null || value === '' || Number.isNaN(Number(value))) return ''

    return Number(value).toLocaleString(intlLocale(language), options)
}

// SCRUM-591: the number part of an amount in minor units (pesewas, cents) -- two decimals, thousands grouped:
// `1,234.56` in English, the language's own separators otherwise (`1 234,56` in French). For a table whose column
// already names the currency; everywhere else use formatMoney. Matches App\Support\Money::amount() in English.
export function formatMoneyAmount(minor, language = {}) {
    const major = Number(minor) / 100
    if (Number.isNaN(major)) return 'NaN'

    // -0 (a zero refund) would otherwise show as "-0.00".
    const value = Object.is(major, -0) ? 0 : major
    if (isEnglish(language.locale)) return groupThousands(value.toFixed(2))

    return formatNumber(value, { minimumFractionDigits: 2, maximumFractionDigits: 2 }, language)
}

// "1234567.50" -> "1,234,567.50" (English; done by hand so it never depends on the browser's own default locale).
function groupThousands(fixed) {
    const [whole, fraction] = fixed.split('.')
    const sign = whole.startsWith('-') ? '-' : ''
    const digits = sign ? whole.slice(1) : whole

    return `${sign}${digits.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}${fraction === undefined ? '' : `.${fraction}`}`
}

// An amount in minor units (pesewas, cents) with its currency code in front: `GHS 1,500.00` (SCRUM-591: thousands
// grouped). The one money format every page shows -- App\Support\Money::format() is its server twin.
export function formatMoney(minor, currency, language = {}) {
    return `${currency} ${formatMoneyAmount(minor, language)}`
}

// SCRUM-591: formatMoney for an amount kept in major units (a therapy's or group's price, a counsellor's listed rate:
// `50`, `"1500.50"`; SCRUM-607: not compensation terms, which are minor units) -- converted to minor units first, so it reads the same as the rest.
// No amount (or not a number) is `--`, as formatMoneyOrDash shows it (review: never "GHS NaN").
export function formatMoneyMajor(major, currency, language = {}) {
    if (major == null || major === '' || !Number.isFinite(Number(major))) return NO_VALUE

    return formatMoney(Math.round(Number(major) * 100), currency, language)
}

// SCRUM-591: what someone typed into an amount field, ready to send -- "1,500" and "1500" are the same amount, 1500.
// Only thousands grouped by commas is undone ("1,500.50" -> 1500.5); a plain number is sent as a number (review: as the
// old number fields sent it, so stored amounts stay numbers); anything else ("1,5", "abc", "") is left as typed for the
// server's validation to refuse. App\Support\Money::parseInput() applies the same rule on the server.
export const GROUPED_AMOUNT = /^-?\d{1,3}(,\d{3})+(\.\d*)?$/
const PLAIN_NUMBER = /^-?\d+(\.\d*)?$/

export function parseMoneyInput(value) {
    if (typeof value !== 'string') return value
    const trimmed = value.trim()
    const plain = GROUPED_AMOUNT.test(trimmed) ? trimmed.replace(/,/g, '') : trimmed

    return PLAIN_NUMBER.test(plain) ? Number(plain) : plain
}

// SCRUM-525: formatMoney for a list or table cell that may have no amount -- `--` when the amount (in minor units) or
// its currency is missing, as the pages that each had their own copy of this showed. Major units (a pricing's
// `amount`, e.g. "50.00") must never come here: formatMoney would show them a hundred times too small.
export const NO_VALUE = '--'

export function formatMoneyOrDash(minor, currency, language = {}) {
    if (minor == null || !currency) return NO_VALUE

    return formatMoney(minor, currency, language)
}

const RELATIVE_UNITS = [
    ['year', 365 * 24 * 60 * 60],
    ['month', 30 * 24 * 60 * 60],
    ['day', 24 * 60 * 60],
    ['hour', 60 * 60],
    ['minute', 60],
    ['second', 1],
]

// "3 hours ago" / "in 2 days". English keeps date-fns' formatDistance wording ("about 3 hours ago", "less than a
// minute ago"), which Intl.RelativeTimeFormat can't reproduce; another language uses Intl.RelativeTimeFormat, in the
// largest whole unit. '' when there's no (valid) date.
export function formatRelative(value, language = {}, now = new Date()) {
    const date = toDate(value, parseISO)
    if (!date) return ''
    if (isEnglish(language.locale)) return formatDistance(date, now, { addSuffix: true })

    // A browser without Intl.RelativeTimeFormat gets the English wording rather than an error.
    if (typeof Intl.RelativeTimeFormat !== 'function') return formatDistance(date, now, { addSuffix: true })

    const seconds = (date.getTime() - now.getTime()) / 1000
    const [unit, size] = RELATIVE_UNITS.find(([, unitSeconds]) => Math.abs(seconds) >= unitSeconds) ?? RELATIVE_UNITS.at(-1)

    // Whole units, truncated -- the unit was picked by floor, so rounding could show "60 seconds" or "2 hours" at 1.6h.
    return relativeFormatter(intlLocale(language)).format(Math.trunc(seconds / size), unit)
}

const relativeFormatters = new Map()

function relativeFormatter(tag) {
    if (!relativeFormatters.has(tag)) relativeFormatters.set(tag, new Intl.RelativeTimeFormat(tag, { numeric: 'auto' }))

    return relativeFormatters.get(tag)
}

// SCRUM-514: a length of time, in minutes, as the session status bar shows it -- the largest friendly unit: minutes
// under an hour; hours and their leftover minutes under a day ("1 hr 59 min"); then whole days. Rounded down to whole
// minutes, never negative: the caller says which way the time runs ("Starts in", "left", "over"), so a negative length
// is shown as its size, and an invalid one as the minimum. Under a minute shows as 1 min -- "0 min left" reads as over.
// Returns the parts, largest first: [{ value, unit }].
export function durationParts(minutes) {
    const size = Math.floor(Math.abs(Number(minutes)))
    const whole = Number.isFinite(size) ? Math.max(1, size) : 1

    if (whole < 60) return [{ value: whole, unit: 'minute' }]
    if (whole < 24 * 60) {
        const parts = [{ value: Math.floor(whole / 60), unit: 'hour' }]
        if (whole % 60) parts.push({ value: whole % 60, unit: 'minute' })

        return parts
    }

    return [{ value: Math.floor(whole / (24 * 60)), unit: 'day' }]
}

// "12 min", "1 hr 59 min", "2 days" -- Intl.NumberFormat's short unit style, in the interface language (English is
// always English here, never the browser's default: these words sit inside an English sentence).
export function formatDuration(minutes, language = {}) {
    const tag = intlLocale(language) ?? 'en'

    return durationParts(minutes).map(({ value, unit }) => {
        try {
            return new Intl.NumberFormat(tag, { style: 'unit', unit, unitDisplay: 'short' }).format(value)
        } catch {
            // A browser without unit formatting.
            return `${value} ${unit}${value === 1 ? '' : 's'}`
        }
    }).join(' ')
}
