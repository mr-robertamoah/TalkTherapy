import { usePage } from '@inertiajs/vue3'
import { formatDate, formatDateString, formatDateTime, formatDuration, formatMoney, formatNumber, formatRelative, intlLocale } from '@/Support/format.js'

// SCRUM-481 (TT-9.3c): resources/js/Support/format.js with the current page's language filled in (the `locale` and
// `supportedLocales` props), read on every call so a page that changes language reformats on its next render.
export default function useFormat() {
    const page = usePage()
    const language = () => ({ locale: page.props.locale, supportedLocales: page.props.supportedLocales ?? [] })

    return {
        intlLocale: () => intlLocale(language()),
        formatDate: (value, options) => formatDate(value, options, language()),
        formatDateString: (value) => formatDateString(value, language()),
        formatDateTime: (value, options) => formatDateTime(value, options, language()),
        formatNumber: (value, options) => formatNumber(value, options, language()),
        formatMoney: (minor, currency) => formatMoney(minor, currency, language()),
        // SCRUM-514: the session status bar's times ("12 min", "1 hr 59 min").
        formatDuration: (minutes) => formatDuration(minutes, language()),
        formatRelative: (value, now) => formatRelative(value, language(), now),
    }
}
