<script setup>
import { computed } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import LocalizedText from '@/Components/LocalizedText.vue'
import useFormat from '@/Composables/useFormat'
import { langFor, t } from '@/Support/i18n'

// SCRUM-586: TalkTherapy's Terms of service, written to match what the app actually does. Readable by anyone -- signed
// out, signed in, suspended, or not yet agreed to them (the layout then shows only what such an account may use). Not yet
// reviewed by a lawyer: see the notice, and the "To be completed after legal review" placeholders. The wording lives in
// lang/{locale}/legal.php (legal.terms.*), English until a language is legal_reviewed; "not an emergency service" is the
// safety group's own line.

const page = usePage()
// SCRUM-579: the one support address, set per server (config/support.php).
const contactEmail = computed(() => page.props.supportEmail)
// SCRUM-600: the organisation parts only where organisations are switched on.
const organizations = computed(() => !!page.props.features?.organizations)

const { formatDateString, formatNumber } = useFormat()

// Every number from TermsController, read from what the app uses -- so the terms can't drift from it.
const props = defineProps({
    version: { type: String, required: true },
    effectiveOn: { type: String, required: true },
    numbers: { type: Object, required: true },
})

const placeholderClass = 'italic text-gray-500'
</script>

<template>
    <Head :title="t('legal.terms.title')" />

    <!-- SCRUM-590: the shared layout -- the signed-in app's header and footer, the signed-out ones, or (a suspended account,
         or one that hasn't agreed to these terms yet) only what it may use. -->
    <AuthenticatedLayout>
    <div class="py-6 sm:py-10 px-4">
        <div class="mx-auto w-full max-w-3xl">
            <article class="bg-white shadow-sm border border-gray-200 rounded-lg p-6 sm:p-8 space-y-8 text-sm text-gray-700 leading-relaxed">
                <header>
                    <LocalizedText as="h1" class="text-2xl font-bold text-gray-900" k="legal.terms.heading" />
                    <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                    <LocalizedText as="p" class="mt-3 text-gray-600" k="legal.terms.version" :replacements="{ version: props.version, date: formatDateString(props.effectiveOn) }" />
                    <LocalizedText as="p" class="mt-4 rounded-md border border-amber-300 bg-amber-50 p-3 text-amber-900" k="legal.terms.draft_notice" />
                    <nav :aria-label="t('legal.terms.nav.label')" :lang="langFor('legal.terms.nav.label')" class="mt-4">
                        <ul class="flex flex-wrap gap-x-4 gap-y-1 text-gray-700">
                            <li><a href="#about" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.about" /></a></li>
                            <li><a href="#service" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.service" /></a></li>
                            <li><a href="#account" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.account" /></a></li>
                            <li><a href="#under-18s" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.under_18" /></a></li>
                            <li><a href="#roles" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.roles" /></a></li>
                            <li><a href="#counsellors" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.counsellors" /></a></li>
                            <li v-if="organizations"><a href="#organisations" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.organisations" /></a></li>
                            <li><a href="#therapies" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.therapies" /></a></li>
                            <li><a href="#group-therapy" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.groups" /></a></li>
                            <li><a href="#session-recordings" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.recordings" /></a></li>
                            <li><a href="#payments" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.payments" /></a></li>
                            <li><a href="#refunds" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.refunds" /></a></li>
                            <li><a href="#earnings" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.earnings" /></a></li>
                            <li><a href="#testing" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.testing" /></a></li>
                            <li><a href="#acceptable-use" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.acceptable_use" /></a></li>
                            <li><a href="#your-content" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.content" /></a></li>
                            <li><a href="#reports" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.reports" /></a></li>
                            <li><a href="#closing" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.closing" /></a></li>
                            <li><a href="#liability" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.liability" /></a></li>
                            <li><a href="#changes" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.changes" /></a></li>
                            <li><a href="#contact" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.nav.contact" /></a></li>
                        </ul>
                    </nav>
                </header>

                <section id="about" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.about.title" />
                    <LocalizedText as="p" k="legal.terms.about.intro" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.about.placeholder" />
                    <p>
                        <LocalizedText k="legal.terms.about.privacy_start" /> <Link :href="route('privacy')" class="underline hover:text-gray-900"><LocalizedText k="legal.terms.about.privacy_link" /></Link><LocalizedText k="legal.terms.about.privacy_end" />
                    </p>
                </section>

                <section id="service" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.service.title" />
                    <LocalizedText as="p" k="legal.terms.service.is" />
                    <LocalizedText as="p" k="legal.terms.service.isnt" />
                    <!-- Crisis wording lives in the safety group only (tests/js/i18n.test.mjs), reviewed by a counsellor. -->
                    <p class="font-medium text-gray-900">
                        <LocalizedText k="safety.help_now.not_emergency_service" /> <LocalizedText k="legal.terms.service.help_now" :replacements="{ button: t('safety.help_now.button') }" />
                    </p>
                </section>

                <section id="account" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.account.title" />
                    <LocalizedText as="p" k="legal.terms.account.details" />
                    <LocalizedText as="p" k="legal.terms.account.secure" />
                    <LocalizedText as="p" k="legal.terms.account.one_person" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.account.placeholder" />
                </section>

                <section id="under-18s" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.under_18.title" />
                    <LocalizedText as="p" k="legal.terms.under_18.guardian" />
                    <LocalizedText as="p" k="legal.terms.under_18.becoming" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.under_18.placeholder" />
                </section>

                <section id="roles" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.roles.title" />
                    <LocalizedText as="p" k="legal.terms.roles.intro" />
                    <ul class="list-disc pl-5 space-y-1">
                        <li><LocalizedText as="strong" k="legal.terms.roles.client_lead" /> <LocalizedText k="legal.terms.roles.client_body" /></li>
                        <li><LocalizedText as="strong" k="legal.terms.roles.counsellor_lead" /> <LocalizedText k="legal.terms.roles.counsellor_body" /></li>
                        <li><LocalizedText as="strong" k="legal.terms.roles.guardian_lead" /> <LocalizedText k="legal.terms.roles.guardian_body" /></li>
                        <li v-if="organizations"><LocalizedText as="strong" k="legal.terms.roles.organisation_lead" /> <LocalizedText k="legal.terms.roles.organisation_body" /></li>
                        <li><LocalizedText as="strong" k="legal.terms.roles.administrator_lead" /> <LocalizedText k="legal.terms.roles.administrator_body" /></li>
                    </ul>
                </section>

                <section id="counsellors" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.counsellors.title" />
                    <LocalizedText as="p" k="legal.terms.counsellors.verification" :replacements="{ months: numbers.verificationMonths }" />
                    <LocalizedText as="p" k="legal.terms.counsellors.revocation" />
                    <LocalizedText as="p" k="legal.terms.counsellors.practice" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.counsellors.placeholder" />
                </section>

                <section v-if="organizations" id="organisations" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.organisations.title" />
                    <LocalizedText as="p" k="legal.terms.organisations.what" />
                    <LocalizedText as="p" k="legal.terms.organisations.sees" />
                    <LocalizedText as="p" k="legal.terms.organisations.paying" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.organisations.placeholder" />
                </section>

                <section id="therapies" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.therapies.title" />
                    <LocalizedText as="p" k="legal.terms.therapies.what" />
                    <ul class="list-disc pl-5 space-y-1">
                        <LocalizedText as="li" k="legal.terms.therapies.start_end" :replacements="{ hours: numbers.sessionEndConfirmHours }" />
                        <LocalizedText as="li" k="legal.terms.therapies.abandon" />
                        <LocalizedText as="li" k="legal.terms.therapies.no_show" />
                        <LocalizedText as="li" k="legal.terms.therapies.in_person" />
                        <LocalizedText as="li" k="legal.terms.therapies.anonymity" />
                    </ul>
                </section>

                <section id="group-therapy" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.groups.title" />
                    <LocalizedText as="p" k="legal.terms.groups.what" />
                    <LocalizedText v-if="organizations" as="p" k="legal.terms.groups.sponsorship" />
                    <LocalizedText as="p" k="legal.terms.groups.payments" />
                    <LocalizedText as="p" k="legal.terms.groups.privacy" />
                </section>

                <section id="session-recordings" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.recordings.title" />
                    <LocalizedText as="p" k="legal.terms.recordings.what" />
                    <LocalizedText as="p" k="legal.terms.recordings.control" />
                    <LocalizedText as="p" k="legal.terms.recordings.other_ways" />
                </section>

                <section id="payments" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.payments.title" />
                    <LocalizedText as="p" k="legal.terms.payments.prices" />
                    <LocalizedText as="p" k="legal.terms.payments.provider" />
                    <LocalizedText as="p" k="legal.terms.payments.fee" :replacements="{ percent: formatNumber(numbers.platformFeePercent) }" />
                    <LocalizedText as="p" k="legal.terms.payments.hold" :replacements="{ minutes: numbers.priceHoldMinutes, hours: numbers.priceHoldWindowHours }" />
                    <LocalizedText as="p" k="legal.terms.payments.price_changed" />
                    <LocalizedText v-if="organizations" as="p" k="legal.terms.payments.organisations" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.payments.placeholder" />
                </section>

                <section id="refunds" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.refunds.title" />
                    <LocalizedText as="p" k="legal.terms.refunds.asking" />
                    <LocalizedText as="p" k="legal.terms.refunds.how" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.refunds.placeholder" />
                </section>

                <section id="earnings" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.earnings.title" />
                    <LocalizedText as="p" k="legal.terms.earnings.what" />
                    <LocalizedText as="p" k="legal.terms.earnings.minimum" :replacements="{ amounts: numbers.minimumPayouts.join(', ') }" />
                    <LocalizedText as="p" k="legal.terms.earnings.held" />
                    <LocalizedText as="p" k="legal.terms.earnings.refunds" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.earnings.placeholder" />
                </section>

                <section id="testing" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.testing.title" />
                    <LocalizedText as="p" k="legal.terms.testing.body" />
                </section>

                <section id="acceptable-use" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.acceptable_use.title" />
                    <LocalizedText as="p" k="legal.terms.acceptable_use.intro" />
                    <ul class="list-disc pl-5 space-y-1">
                        <LocalizedText as="li" k="legal.terms.acceptable_use.harm" />
                        <LocalizedText as="li" k="legal.terms.acceptable_use.pretend" />
                        <LocalizedText as="li" k="legal.terms.acceptable_use.share" />
                        <LocalizedText as="li" k="legal.terms.acceptable_use.illegal" />
                        <LocalizedText as="li" k="legal.terms.acceptable_use.advertise" />
                        <LocalizedText as="li" k="legal.terms.acceptable_use.misuse_help" />
                        <LocalizedText as="li" k="legal.terms.acceptable_use.security" />
                    </ul>
                </section>

                <section id="your-content" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.content.title" />
                    <LocalizedText as="p" k="legal.terms.content.body" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.content.placeholder" />
                </section>

                <section id="reports" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.reports.title" />
                    <LocalizedText as="p" k="legal.terms.reports.reporting" />
                    <LocalizedText as="p" k="legal.terms.reports.suspensions" />
                    <LocalizedText as="p" k="legal.terms.reports.appeals" />
                    <LocalizedText as="p" k="legal.terms.reports.while_suspended" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.reports.placeholder" />
                </section>

                <section id="closing" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.closing.title" />
                    <LocalizedText as="p" k="legal.terms.closing.how" :replacements="{ days: numbers.closedAccountDays }" />
                    <LocalizedText as="p" k="legal.terms.closing.kept" />
                </section>

                <section id="liability" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.liability.title" />
                    <LocalizedText as="p" k="legal.terms.liability.body" />
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.liability.placeholder" />
                </section>

                <section id="changes" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.changes.title" />
                    <LocalizedText as="p" k="legal.terms.changes.notice" />
                    <LocalizedText as="p" k="legal.terms.changes.small" />
                    <LocalizedText as="p" k="legal.terms.changes.record" />
                </section>

                <section id="contact" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.terms.contact.title" />
                    <p>
                        <LocalizedText k="legal.terms.contact.questions" /> <a :href="`mailto:${contactEmail}`" class="underline hover:text-gray-900">{{ contactEmail }}</a>
                    </p>
                    <LocalizedText as="p" :class="placeholderClass" k="legal.terms.contact.placeholder" />
                </section>
            </article>
        </div>
    </div>
    </AuthenticatedLayout>
</template>
