<script setup>
import { computed, nextTick, onMounted } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import ContactForm from '@/Components/ContactForm.vue'
import LocalizedText from '@/Components/LocalizedText.vue'
import useHelpNow from '@/Composables/useHelpNow'
import { langFor, t } from '@/Support/i18n'

// SCRUM-583 (SCRUM-560 M5): the help and support page (SupportController) -- for guests and signed-in people (the layout
// works for both, as on About). First a pointer to "I need help now" (this page is slow help), then common questions
// (lang/en/support.php), where the guided tours are, and the "Contact us" form at #contact. A "Contact support" link may
// have set the form's type and what it is about (the server checked it -- `about` is only ever the person's own).
const props = defineProps({
    topic: { type: String, default: null },
    about: { type: Object, default: null },
    aboutAnonymous: { type: Boolean, default: false },
})

// The FAQ, in order (support.faq.<key>.q / .a) -- literal keys, so the key checks find them. SCRUM-600: the organisations
// entry only while organisations are switched on for this server.
const faq = computed(() => [
    { key: 'account', q: t('support.faq.account.q'), a: t('support.faq.account.a') },
    { key: 'find_counsellor', q: t('support.faq.find_counsellor.q'), a: t('support.faq.find_counsellor.a') },
    { key: 'requests', q: t('support.faq.requests.q'), a: t('support.faq.requests.a') },
    { key: 'sessions', q: t('support.faq.sessions.q'), a: t('support.faq.sessions.a') },
    { key: 'payments', q: t('support.faq.payments.q'), a: t('support.faq.payments.a') },
    { key: 'anonymous', q: t('support.faq.anonymous.q'), a: t('support.faq.anonymous.a') },
    { key: 'guardians', q: t('support.faq.guardians.q'), a: t('support.faq.guardians.a') },
    ...(usePage().props.features?.organizations ? [{ key: 'organisations', q: t('support.faq.organisations.q'), a: t('support.faq.organisations.a') }] : []),
    { key: 'privacy', q: t('support.faq.privacy.q'), a: t('support.faq.privacy.a') },
    { key: 'close_account', q: t('support.faq.close_account.q'), a: t('support.faq.close_account.a') },
])

const page = usePage()
const user = computed(() => page.props.auth?.user ?? null)
const supportEmail = computed(() => page.props.supportEmail)
// SCRUM-590: a suspended account reaches this page and its form (EnsureAccountIsNotSuspended), and nothing else. SCRUM-586:
// nor, until it agrees, does one that hasn't agreed to the Terms of service (RequireTermsAcceptance).
const restricted = computed(() => !!page.props.auth?.suspended || !!page.props.auth?.termsPending)
const prefill = computed(() => ({ topic: props.topic, about: props.about, aboutAnonymous: props.aboutAnonymous }))
const { show: showHelp } = useHelpNow()

// Arriving at /support#contact (a "Contact support" link): the browser can't scroll there before the page has rendered.
onMounted(async () => {
    if (window.location.hash !== '#contact') return
    await nextTick()
    document.getElementById('contact')?.scrollIntoView()
})
</script>

<template>
    <Head :title="t('support.title')" />

    <AuthenticatedLayout>
        <div class="mx-auto w-full max-w-3xl px-4 py-8 sm:px-6 space-y-6">
            <!-- Urgent help first: this page and its form are slow. -->
            <section class="rounded-lg border border-red-200 bg-white p-4 sm:p-6 shadow-sm" aria-labelledby="support-urgent-title">
                <LocalizedText as="h2" id="support-urgent-title" class="text-base font-semibold text-gray-900" k="safety.support_page.title" />
                <LocalizedText as="p" class="mt-1 text-sm text-gray-700" k="safety.support_page.body" />
                <button
                    type="button"
                    class="mt-3 inline-flex min-h-[44px] items-center rounded-md bg-red-700 px-4 text-sm font-semibold text-white hover:bg-red-800 focus:outline-none focus-visible:ring-4 focus-visible:ring-red-300"
                    :lang="langFor('safety.help_now.button')"
                    @click="showHelp"
                >{{ t('safety.help_now.button') }}</button>
            </section>

            <header>
                <h1 class="text-2xl font-bold text-gray-900">{{ t('support.heading') }}</h1>
                <p class="mt-2 text-sm text-gray-700">{{ t('support.intro') }}</p>
                <nav :aria-label="t('support.nav.label')" class="mt-3">
                    <ul class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        <li><a href="#faq" class="text-indigo-700 underline hover:text-indigo-900">{{ t('support.nav.faq') }}</a></li>
                        <li v-if="!restricted"><a href="#tours" class="text-indigo-700 underline hover:text-indigo-900">{{ t('support.nav.tours') }}</a></li>
                        <li><a href="#contact" class="text-indigo-700 underline hover:text-indigo-900">{{ t('support.nav.contact') }}</a></li>
                    </ul>
                </nav>
            </header>

            <section id="faq" class="rounded-lg border border-gray-200 bg-white p-4 sm:p-6 shadow-sm scroll-mt-20" aria-labelledby="support-faq-title">
                <h2 id="support-faq-title" class="text-lg font-semibold text-gray-900">{{ t('support.faq_heading') }}</h2>
                <div class="mt-3 divide-y divide-gray-200">
                    <details v-for="item in faq" :key="item.key" class="group py-3">
                        <summary class="flex cursor-pointer list-none items-start justify-between gap-3 rounded text-sm font-semibold text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 [&::-webkit-details-marker]:hidden">
                            <span>{{ item.q }}</span>
                            <span class="shrink-0 text-gray-500 transition-transform group-open:rotate-45" aria-hidden="true">+</span>
                        </summary>
                        <p class="mt-2 text-sm text-gray-700">{{ item.a }}</p>
                    </details>
                </div>
            </section>

            <!-- SCRUM-590: not for a suspended account -- it can't open those pages. -->
            <section v-if="!restricted" id="tours" class="rounded-lg border border-gray-200 bg-white p-4 sm:p-6 shadow-sm scroll-mt-20" aria-labelledby="support-tours-title">
                <h2 id="support-tours-title" class="text-lg font-semibold text-gray-900">{{ t('support.tours.heading') }}</h2>
                <p class="mt-2 text-sm text-gray-700">{{ t('support.tours.body') }}</p>
                <p class="mt-3 text-sm font-semibold text-gray-900">{{ t('support.tours.pages') }}</p>
                <ul class="mt-1 list-disc pl-5 text-sm text-gray-700 space-y-1">
                    <li><Link :href="route('home')" class="text-indigo-700 underline hover:text-indigo-900">{{ t('support.tours.home') }}</Link></li>
                    <template v-if="user">
                        <li><Link :href="route('profile.show')" class="text-indigo-700 underline hover:text-indigo-900">{{ t('support.tours.profile') }}</Link></li>
                        <li><Link :href="route('preferences')" class="text-indigo-700 underline hover:text-indigo-900">{{ t('support.tours.preferences') }}</Link></li>
                        <li>{{ t('support.tours.therapy') }}</li>
                    </template>
                </ul>
            </section>

            <section id="contact" class="rounded-lg border border-gray-200 bg-white p-4 sm:p-6 shadow-sm scroll-mt-20" aria-labelledby="support-contact-title">
                <h2 id="support-contact-title" class="text-lg font-semibold text-gray-900">{{ t('support.contact.heading') }}</h2>
                <p class="mt-2 text-sm text-gray-700">{{ t('support.contact.intro') }}</p>
                <p v-if="supportEmail" class="mt-1 text-sm text-gray-700">
                    {{ t('support.contact.email') }} <a :href="`mailto:${supportEmail}`" class="break-all text-indigo-700 underline hover:text-indigo-900">{{ supportEmail }}</a>.
                </p>
                <div class="mt-4">
                    <ContactForm id-prefix="contact-page" :prefill="prefill" />
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
