import { usePage } from '@inertiajs/vue3'
import { isContactSupportMessage, pageContext, supportUrl } from '@/Support/contactSupport'

// SCRUM-583 (SCRUM-560 M5): links to the /support page's contact form. url() takes { topic, therapy, group, session };
// forPage() adds what the page on screen is about (a therapy's or group's own page) -- the context comes from the page,
// never from an error. See Support/contactSupport.js.
export default function useContactSupport() {
    const page = usePage()

    function url(context = {}) {
        return supportUrl(context)
    }

    function forPage(extra = {}) {
        return supportUrl({ topic: 'HELP', ...pageContext(page), ...extra })
    }

    return { url, forPage, isContactSupportMessage }
}
