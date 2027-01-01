<script setup>
import { computed } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import LocalizedText from '@/Components/LocalizedText.vue'
import { langFor, t } from '@/Support/i18n'

// SCRUM-579: the one support address, shared by HandleInertiaRequestsV2 from config/support.php (SUPPORT_EMAIL, else
// MAIL_FROM_ADDRESS) -- set per server, never written here.
const contactEmail = computed(() => usePage().props.supportEmail)

// SCRUM-361/364: TalkTherapy's privacy policy, written to match what the app actually does
// (SCRUM-338/340/359/360). The controller and contact details are the user's (2026-11-01). It must be readable by
// anyone, including a suspended account: SCRUM-590's layout shows a suspended account only what it may use. Not yet reviewed by a lawyer -- see the notice below.
// SCRUM-482: the wording lives in lang/{locale}/legal.php (legal.privacy.*), English until a language is legal_reviewed.

// SCRUM-368: from config (routes/web.php), so the policy can't drift from what the app does.
defineProps({
    retentionDays: { type: Object, required: true },
})
</script>

<template>
    <Head :title="t('legal.privacy.title')" />

    <!-- SCRUM-590: the shared layout -- the signed-in app's header and footer, the signed-out ones, or (a suspended
         account) only Privacy, Help and support, Contact us and Sign out. -->
    <AuthenticatedLayout>
    <div class="py-6 sm:py-10 px-4">
        <div class="mx-auto w-full max-w-3xl">
            <article class="bg-white shadow-sm border border-gray-200 rounded-lg p-6 sm:p-8 space-y-8 text-sm text-gray-700 leading-relaxed">
                <header>
                    <LocalizedText as="h1" class="text-2xl font-bold text-gray-900" k="legal.privacy.heading" />
                    <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                    <LocalizedText as="p" class="mt-4 rounded-md border border-amber-300 bg-amber-50 p-3 text-amber-900" k="legal.privacy.draft_notice" />
                    <nav :aria-label="t('legal.privacy.nav.label')" :lang="langFor('legal.privacy.nav.label')" class="mt-4">
                        <ul class="flex flex-wrap gap-x-4 gap-y-1 text-gray-700">
                            <li><a href="#who-we-are" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.who" /></a></li>
                            <li><a href="#what-we-collect" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.collect" /></a></li>
                            <li><a href="#google-sign-in" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.google" /></a></li>
                            <li><a href="#why" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.why" /></a></li>
                            <li><a href="#sharing" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.sharing" /></a></li>
                            <li><a href="#confidential-messages" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.confidential" /></a></li>
                            <li><a href="#journal" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.journal" /></a></li>
                            <li><a href="#check-ins" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.check_ins" /></a></li>
                            <li><a href="#counsellor-notes" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.counsellor_notes" /></a></li>
                            <li><a href="#session-recordings" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.recordings" /></a></li>
                            <li><a href="#urgent-help" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.urgent" /></a></li>
                            <li><a href="#safety-flags" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.safety_flags" /></a></li>
                            <li><a href="#administrator-access" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.admin_access" /></a></li>
                            <li><a href="#retention" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.retention" /></a></li>
                            <li><a href="#cookies" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.cookies" /></a></li>
                            <li><a href="#rights" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.rights" /></a></li>
                            <li><a href="#contact" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.nav.contact" /></a></li>
                        </ul>
                    </nav>
                </header>

                <section id="who-we-are" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.who.title" />
                    <p>
                        <LocalizedText k="legal.privacy.who.run_by" /> <LocalizedText as="strong" k="legal.privacy.who.controller" /><LocalizedText k="legal.privacy.who.responsibility" /> <a :href="`mailto:${contactEmail}`" class="underline hover:text-gray-900">{{ contactEmail }}</a>.
                    </p>
                </section>

                <section id="what-we-collect" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.collect.title" />
                    <ul class="list-disc pl-5 space-y-1">
                        <li><LocalizedText as="strong" k="legal.privacy.collect.account_lead" /> <LocalizedText k="legal.privacy.collect.account_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.collect.preferences_lead" /> <LocalizedText k="legal.privacy.collect.preferences_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.collect.therapy_lead" /> <LocalizedText k="legal.privacy.collect.therapy_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.collect.counsellors_lead" /> <LocalizedText k="legal.privacy.collect.counsellors_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.collect.identity_lead" /> <LocalizedText k="legal.privacy.collect.identity_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.collect.payments_lead" /> <LocalizedText k="legal.privacy.collect.payments_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.collect.technical_lead" /> <LocalizedText k="legal.privacy.collect.technical_body" /></li>
                    </ul>
                </section>

                <!-- SCRUM-455 (Google sign-in, SCRUM-112) -->
                <section id="google-sign-in" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.google.title" />
                    <LocalizedText as="p" k="legal.privacy.google.intro" />
                    <ul class="list-disc pl-5 space-y-1">
                        <li><LocalizedText as="strong" k="legal.privacy.google.keep_lead" /> <LocalizedText k="legal.privacy.google.keep_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.google.dont_keep_lead" /> <LocalizedText k="legal.privacy.google.dont_keep_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.google.disconnect_lead" /> <LocalizedText k="legal.privacy.google.disconnect_body" /></li>
                    </ul>
                </section>

                <section id="why" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.why.title" />
                    <ul class="list-disc pl-5 space-y-1">
                        <li><LocalizedText as="strong" k="legal.privacy.why.provide_lead" /> <LocalizedText k="legal.privacy.why.provide_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.why.consent_lead" /> <LocalizedText k="legal.privacy.why.consent_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.why.safety_lead" /> <LocalizedText k="legal.privacy.why.safety_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.why.legal_lead" /><LocalizedText k="legal.privacy.why.legal_body" /></li>
                    </ul>
                    <LocalizedText as="p" k="legal.privacy.why.no_selling" />
                </section>

                <section id="sharing" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.sharing.title" />
                    <ul class="list-disc pl-5 space-y-1">
                        <li><LocalizedText as="strong" k="legal.privacy.sharing.counsellors_lead" /> <LocalizedText k="legal.privacy.sharing.counsellors_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.sharing.consults_lead" /> <LocalizedText k="legal.privacy.sharing.consults_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.sharing.guardian_lead" /> <LocalizedText k="legal.privacy.sharing.guardian_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.sharing.administrators_lead" /><LocalizedText k="legal.privacy.sharing.administrators_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.sharing.providers_lead" /> <LocalizedText k="legal.privacy.sharing.providers_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.sharing.fonts_lead" /><LocalizedText k="legal.privacy.sharing.fonts_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.sharing.pwned_lead" /><LocalizedText k="legal.privacy.sharing.pwned_body" /></li>
                        <li><LocalizedText as="strong" k="legal.privacy.sharing.authorities_lead" /><LocalizedText k="legal.privacy.sharing.authorities_body" /></li>
                    </ul>
                </section>

                <section id="confidential-messages" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.confidential.title" />
                    <LocalizedText as="p" k="legal.privacy.confidential.intro" />
                    <LocalizedText as="p" k="legal.privacy.confidential.exception" />
                    <ul class="list-disc pl-5 space-y-1">
                        <LocalizedText as="li" k="legal.privacy.confidential.while_open" />
                        <LocalizedText as="li" k="legal.privacy.confidential.conversation" />
                        <LocalizedText as="li" k="legal.privacy.confidential.reported_person" />
                        <LocalizedText as="li" k="legal.privacy.confidential.not_involved" />
                        <LocalizedText as="li" k="legal.privacy.confidential.reason" />
                    </ul>
                    <LocalizedText as="p" k="legal.privacy.confidential.recorded" />
                </section>

                <!-- SCRUM-36/38 -->
                <section id="journal" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.journal.title" />
                    <LocalizedText as="p" k="legal.privacy.journal.private" />
                    <LocalizedText as="p" k="legal.privacy.journal.kept" />
                </section>

                <!-- SCRUM-438 -->
                <section id="counsellor-notes" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.counsellor_notes.title" />
                    <LocalizedText as="p" k="legal.privacy.counsellor_notes.body" />
                </section>

                <!-- SCRUM-37 -->
                <section id="check-ins" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.check_ins.title" />
                    <LocalizedText as="p" k="legal.privacy.check_ins.seen_by" />
                    <LocalizedText as="p" k="legal.privacy.check_ins.attention" />
                </section>

                <!-- SCRUM-494 (SCRUM-29): session recording. Pending SCRUM-364's legal review; recording stays off until then. -->
                <section id="session-recordings" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.recordings.title" />
                    <LocalizedText as="p" k="legal.privacy.recordings.what" />
                    <LocalizedText as="p" k="legal.privacy.recordings.provider" />
                    <LocalizedText as="p" k="legal.privacy.recordings.kept" :replacements="{ days: retentionDays.sessionRecording }" />
                    <LocalizedText as="p" k="legal.privacy.recordings.deleted" />
                    <LocalizedText as="p" k="legal.privacy.recordings.concern" :replacements="{ hold_days: retentionDays.sessionRecordingHoldMax }" />
                    <LocalizedText as="p" k="legal.privacy.recordings.who" />
                </section>

                <!-- SCRUM-33 (TT-4.4c): the quick help chat. -->
                <section id="urgent-help" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.urgent.title" />
                    <LocalizedText as="p" k="legal.privacy.urgent.request" />
                    <LocalizedText as="p" k="legal.privacy.urgent.summary" />
                    <LocalizedText as="p" k="legal.privacy.urgent.administrators" />
                    <!-- SCRUM-398/399 -->
                    <LocalizedText as="p" k="legal.privacy.urgent.reports" />
                    <LocalizedText as="p" k="legal.privacy.urgent.alerts" />
                </section>

                <!-- SCRUM-32 (TT-4.3c): counsellors' safety flags. Pending the legal read. -->
                <section id="safety-flags" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.safety_flags.title" />
                    <LocalizedText as="p" k="legal.privacy.safety_flags.raised" />
                    <LocalizedText as="p" k="legal.privacy.safety_flags.handled" />
                    <LocalizedText as="p" k="legal.privacy.safety_flags.outcome" />
                </section>

                <section id="administrator-access" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.admin_access.title" />
                    <LocalizedText as="p" k="legal.privacy.admin_access.scope" />
                    <LocalizedText as="p" k="legal.privacy.admin_access.recorded" />
                </section>

                <section id="retention" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.retention.title" />
                    <ul class="list-disc pl-5 space-y-1">
                        <LocalizedText as="li" k="legal.privacy.retention.open" />
                        <LocalizedText as="li" k="legal.privacy.retention.closed_account" :replacements="{ days: retentionDays.closedAccount }" />
                        <LocalizedText as="li" k="legal.privacy.retention.messages" />
                        <LocalizedText as="li" k="legal.privacy.retention.counsellor_profile" :replacements="{ days: retentionDays.counsellorProfile }" />
                        <LocalizedText as="li" k="legal.privacy.retention.records_kept" />
                        <!-- SCRUM-586 -->
                        <LocalizedText as="li" k="legal.privacy.retention.terms_agreements" />
                        <LocalizedText as="li" k="legal.privacy.retention.admin_reads" />
                        <LocalizedText as="li" k="legal.privacy.retention.verification_history" />
                        <LocalizedText as="li" k="legal.privacy.retention.help_chat" :replacements="{ days: retentionDays.helpChat }" />
                        <LocalizedText v-if="retentionDays.notifications" as="li" k="legal.privacy.retention.notifications" :replacements="{ days: retentionDays.notifications }" />
                        <LocalizedText v-if="retentionDays.sessionPin" as="li" k="legal.privacy.retention.session_pin" :replacements="{ days: retentionDays.sessionPin }" />
                        <li>
                            <LocalizedText k="legal.privacy.retention.support_messages" />
                            <template v-if="retentionDays.contactMessage">
                                {{ ' ' }}<LocalizedText k="legal.privacy.retention.support_messages_period" :replacements="{ days: retentionDays.contactMessage }" />
                            </template>
                        </li>
                        <LocalizedText v-if="retentionDays.sessionEndConcern" as="li" k="legal.privacy.retention.session_end_concern" :replacements="{ days: retentionDays.sessionEndConcern }" />
                        <LocalizedText as="li" k="legal.privacy.retention.documents" />
                    </ul>
                </section>

                <section id="documents" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.documents.title" />
                    <ul class="list-disc pl-5 space-y-1">
                        <LocalizedText as="li" k="legal.privacy.documents.identity" :replacements="{ days: retentionDays.identityDocument }" />
                        <LocalizedText as="li" k="legal.privacy.documents.rejected" :replacements="{ days: retentionDays.licenseRejected }" />
                        <LocalizedText as="li" k="legal.privacy.documents.national_id" :replacements="{ days: retentionDays.nationalId }" />
                        <LocalizedText as="li" k="legal.privacy.documents.abandoned" :replacements="{ days: retentionDays.licenseAbandoned }" />
                    </ul>
                    <LocalizedText as="p" k="legal.privacy.documents.file_gone" />
                </section>

                <section id="suspensions" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.suspensions.title" />
                    <LocalizedText as="p" k="legal.privacy.suspensions.intro" />
                    <ul class="list-disc pl-5 space-y-1">
                        <LocalizedText as="li" k="legal.privacy.suspensions.no_deleting" />
                        <LocalizedText as="li" k="legal.privacy.suspensions.payouts" />
                        <LocalizedText as="li" k="legal.privacy.suspensions.clients" />
                        <LocalizedText as="li" k="legal.privacy.suspensions.records" />
                    </ul>
                </section>
                <section id="cookies" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.cookies.title" />
                    <LocalizedText as="p" k="legal.privacy.cookies.body" />
                </section>

                <section id="rights" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.rights.title" />
                    <LocalizedText as="p" k="legal.privacy.rights.intro" />
                    <ul class="list-disc pl-5 space-y-1">
                        <LocalizedText as="li" k="legal.privacy.rights.access" />
                        <LocalizedText as="li" k="legal.privacy.rights.correct" />
                        <LocalizedText as="li" k="legal.privacy.rights.delete" />
                        <LocalizedText as="li" k="legal.privacy.rights.stop" />
                    </ul>
                    <LocalizedText as="p" k="legal.privacy.rights.complain" />
                    <!-- SCRUM-50: needs signing in (a signed-out visitor is sent to sign in first). SCRUM-590: not offered to a
                         suspended account, which can't open it. SCRUM-586: nor to one that hasn't agreed to the Terms of service yet. -->
                    <p v-if="!$page.props.auth?.suspended && !$page.props.auth?.termsPending">
                        <LocalizedText k="legal.privacy.rights.your_data_start" /> <Link :href="route('profile.your-data')" class="underline hover:text-gray-900"><LocalizedText k="legal.privacy.rights.your_data_link" /></Link>.
                    </p>
                </section>

                <section id="children" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.children.title" />
                    <LocalizedText as="p" k="legal.privacy.children.body" />
                </section>

                <section id="contact" class="space-y-2">
                    <LocalizedText as="h2" class="text-lg font-semibold text-gray-900" k="legal.privacy.contact.title" />
                    <p>
                        <LocalizedText k="legal.privacy.contact.questions" /> <a :href="`mailto:${contactEmail}`" class="underline hover:text-gray-900">{{ contactEmail }}</a> <LocalizedText k="legal.privacy.contact.changes" />
                    </p>
                </section>
            </article>
        </div>
    </div>
    </AuthenticatedLayout>
</template>
