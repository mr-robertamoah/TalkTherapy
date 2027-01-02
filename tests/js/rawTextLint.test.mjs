// SCRUM-480 (TT-9.3b): a warning (a failure only in ENFORCED files, below) -- English typed straight into the template of a component that
// already uses the translations (imports @/Support/i18n or uses <LocalizedText>), so it's caught as pages are moved
// over (TT-9.3d onwards). The repo has no ESLint; this stands in for a raw-text lint rule. Admin pages stay English and
// are skipped. Run with `npm run test:js`; warnings print as test diagnostics.
//
// SCRUM-482 (TT-9.3d): a file whose strings have been moved into lang/ is listed in ENFORCED, and there raw text fails
// the test instead -- whether or not the file uses the translations. Each later slice (TT-9.3e onwards) appends the
// files it moves; everything else stays warning-only.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'

const ROOT = new URL('../../', import.meta.url).pathname
const ADMIN = /^resources\/js\/(Pages\/Admin|Components\/Admin|Layouts\/AdminLayout\.vue)/

export const ENFORCED = [
    // TT-9.3d (SCRUM-482): guest pages, auth pages and what only they show, privacy (legal.*), help-now (safety.*).
    'resources/js/Pages/About.vue',
    'resources/js/Pages/PublicTherapies.vue',
    'resources/js/Pages/Privacy.vue',
    'resources/js/Layouts/GuestLayout.vue',
    'resources/js/Pages/Auth/Login.vue',
    'resources/js/Pages/Auth/Register.vue',
    'resources/js/Pages/Auth/ForgotPassword.vue',
    'resources/js/Pages/Auth/ResetPassword.vue',
    'resources/js/Pages/Auth/VerifyEmail.vue',
    'resources/js/Pages/Auth/ConfirmPassword.vue',
    'resources/js/Components/GoogleSignInButton.vue',
    'resources/js/Components/OrDivider.vue',
    'resources/js/Components/PasswordHints.vue',
    'resources/js/Components/HelpNow/EmergencyNumbersPanel.vue',
    'resources/js/Components/HelpNow/HelpNowRoot.vue',
    'resources/js/Components/HelpNow/HelpPushSettings.vue',
    'resources/js/Components/HelpNow/HelpRingModal.vue',
    'resources/js/Components/HelpNow/ReportHelpRequestModal.vue',
    // TT-9.3e (SCRUM-483): the signed-in layout and what it shows on every page (layout.*), the generic shared
    // components with text of their own (ui.*), and the text-free ones (modals, buttons, nav links, pagination) so
    // none gains English later.
    'resources/js/Layouts/AuthenticatedLayout.vue',
    'resources/js/Components/Footer.vue',
    'resources/js/Components/Notifications/NotificationBell.vue',
    'resources/js/Components/EmailVerificationNotice.vue',
    'resources/js/Components/ContactUsModal.vue',
    'resources/js/Components/CreateTherapyButton.vue',
    'resources/js/Components/BecomeCounsellorButton.vue',
    'resources/js/Components/Alert.vue',
    'resources/js/Components/HelpButton.vue',
    'resources/js/Components/HelpModal.vue',
    'resources/js/Components/ApplicationLogo.vue',
    'resources/js/Components/Dropdown.vue',
    'resources/js/Components/DropdownLink.vue',
    'resources/js/Components/NavLink.vue',
    'resources/js/Components/ResponsiveNavLink.vue',
    'resources/js/Components/StyledLink.vue',
    'resources/js/Components/Modal.vue',
    'resources/js/Components/MiniModal.vue',
    // SCRUM-511: the shared card and titled page section (text-free).
    'resources/js/Components/Card.vue',
    'resources/js/Components/PageSection.vue',
    'resources/js/Components/FormLoader.vue',
    'resources/js/Components/PrimaryButton.vue',
    'resources/js/Components/SecondaryButton.vue',
    'resources/js/Components/DangerButton.vue',
    'resources/js/Components/Pagination.vue',
    // TT-9.3f (SCRUM-484): the counsellor profile page and its verify-form partial, the counsellor cards (Home's lists,
    // search results and the request picker, the details dialog), the verification and "Counsellor of the month"
    // badges and consent card, the Requests dialog (counsellors.*, requests.*), the small shared pieces they show
    // (ui.*), and the text-free ones they render.
    'resources/js/Pages/Profile/Counsellor/Show.vue',
    'resources/js/Pages/Profile/Counsellor/LicenseAuthoritySection.vue',
    // SCRUM-522 (UI-13): the counsellor settings page, its sections and the profile's split-out cards.
    'resources/js/Pages/Profile/Counsellor/Settings.vue',
    'resources/js/Pages/Profile/Counsellor/Partials/CounsellorProfileSettingsSection.vue',
    'resources/js/Pages/Profile/Counsellor/Partials/CounsellorVerificationSection.vue',
    'resources/js/Pages/Profile/Counsellor/Partials/CounsellorVerifyModal.vue',
    'resources/js/Pages/Profile/Counsellor/Partials/CounsellorPayoutsSection.vue',
    'resources/js/Pages/Profile/Counsellor/Partials/CounsellorDeleteSection.vue',
    'resources/js/Pages/Profile/Counsellor/Partials/CounsellorPreferencesCard.vue',
    'resources/js/Pages/Profile/Counsellor/Partials/CounsellorActivitiesCard.vue',
    'resources/js/Components/CounsellorCard.vue',
    'resources/js/Components/RecognitionBadge.vue',
    'resources/js/Components/OwnRecognitionsCard.vue',
    'resources/js/Components/CounsellorComponent.vue',
    'resources/js/Components/CounsellorModal.vue',
    'resources/js/Components/CounsellorVerificationBadge.vue',
    'resources/js/Components/CounsellorVerificationStatusCard.vue',
    'resources/js/Components/CounsellorCreationSteps.vue',
    'resources/js/Components/RequestModal.vue',
    'resources/js/Components/RequestBadge.vue',
    'resources/js/Components/FeeWaivedBadge.vue',
    'resources/js/Components/CopyLinkField.vue',
    'resources/js/Components/ProfileEditButton.vue',
    'resources/js/Components/PreferenceMatchMark.vue',
    'resources/js/Components/Avatar.vue',
    'resources/js/Components/Item.vue',
    'resources/js/Components/RequirementStatus.vue',
    'resources/js/Components/PlaceholderLoaders/CounsellorCardLoader.vue',
    'resources/js/Components/InputLabel.vue',
    'resources/js/Components/InputError.vue',
    'resources/js/Components/TextInput.vue',
    // TT-9.3g (SCRUM-485): the profile settings page and its sections (profile.*), the counsellor's edit dialogs
    // (counsellors.edit.*), the shared image picker and pickable item (ui.*), the display-language setting, the guest
    // footer switcher and the one-time language offer, and the text-free ones they render.
    'resources/js/Pages/Profile/Show.vue',
    'resources/js/Pages/Profile/Partials/BecomeCounsellorForm.vue',
    'resources/js/Pages/Profile/Partials/DeleteUserForm.vue',
    'resources/js/Pages/Profile/Partials/DisplayLanguageSection.vue',
    'resources/js/Pages/Profile/Partials/GoogleSignInSection.vue',
    'resources/js/Pages/Profile/Partials/NotificationChannelsForm.vue',
    'resources/js/Pages/Profile/Partials/NotificationRetentionForm.vue',
    'resources/js/Pages/Profile/Partials/TherapiesSection.vue',
    'resources/js/Pages/Profile/Partials/TwoFactorSection.vue',
    'resources/js/Pages/Profile/Partials/UpdateAvatarForm.vue',
    'resources/js/Pages/Profile/Partials/UpdatePasswordForm.vue',
    'resources/js/Pages/Profile/Partials/UpdateProfileInformationForm.vue',
    'resources/js/Pages/Profile/Partials/VerifyEmailSection.vue',
    'resources/js/Components/SetPasswordPointer.vue',
    'resources/js/Components/GuardianshipSection.vue',
    'resources/js/Components/AddGuardianModal.vue',
    'resources/js/Components/AgeVerificationSection.vue',
    'resources/js/Components/TestimonialSection.vue',
    'resources/js/Components/CreateTestimonialModal.vue',
    'resources/js/Components/UpdateTestimonialModal.vue',
    'resources/js/Components/UpdateCounsellorContact.vue',
    'resources/js/Components/UpdateCounsellorInformation.vue',
    'resources/js/Components/UpdateCounsellorPreferences.vue',
    'resources/js/Components/UpdateCounsellorImages.vue',
    'resources/js/Components/UpdateCounsellorPricing.vue',
    'resources/js/Components/UpdateCounsellorPayoutDestination.vue',
    'resources/js/Components/CreateLicensingAuthorityModal.vue',
    'resources/js/Components/ImageUploadField.vue',
    'resources/js/Components/LocaleOfferBar.vue',
    'resources/js/Components/FooterLocaleSwitcher.vue',
    'resources/js/Components/CardActions.vue',
    'resources/js/Components/Checkbox.vue',
    'resources/js/Components/Select.vue',
    'resources/js/Components/TextBox.vue',
    // SCRUM-492 (TT-3.4e): the call panel's recording indicator and controls (video.recording.*), written translated.
    'resources/js/Components/VideoRecordingIndicator.vue',
    'resources/js/Components/VideoRecordingControls.vue',
    // SCRUM-493 (TT-3.4f): the session recordings lists (recordings.*), written translated.
    'resources/js/Components/SessionRecordingsList.vue',
    'resources/js/Components/SessionRecordingsCard.vue',
    'resources/js/Pages/Profile/Partials/YourDataRecordings.vue',
    // SCRUM-501 (TT-4.43c): "Open to offers" -- the form switches, the counsellor's list and preview, the guardian's
    // controls (offers.*), written translated.
    'resources/js/Components/OpenToOffers/OpenToOffersFields.vue',
    'resources/js/Components/OpenToOffers/OpenToOffersSection.vue',
    'resources/js/Components/OpenToOffers/OfferPreviewCard.vue',
    'resources/js/Components/OpenToOffers/TherapyOfferPreview.vue',
    'resources/js/Components/OpenToOffers/GuardianOffersPanel.vue',
    'resources/js/Components/OpenToOffers/OfferToHelpConfirm.vue',
    // SCRUM-512: the shared button base and the warning variant (text-free).
    'resources/js/Components/BaseButton.vue',
    'resources/js/Components/WarningButton.vue',
    // SCRUM-513: the shared confirmation dialog (ui.confirm.*; callers pass the rest).
    'resources/js/Components/ConfirmDialog.vue',
    'resources/js/Components/NavCountBadge.vue',
    // SCRUM-514: the session status bar (therapy.status_bar.*), written translated.
    'resources/js/Components/SessionStatusBar.vue',
    // SCRUM-515: the therapy page's header actions and "More" menu, its sessions/topics/discussions cards, and the
    // shared menu button and disclosure (therapy.page.*), written translated.
    'resources/js/Components/ActionMenu.vue',
    'resources/js/Components/DisclosureSection.vue',
    'resources/js/Components/TherapyActions.vue',
    'resources/js/Components/TherapyRecentSections.vue',
    'resources/js/Components/TherapyDiscussions.vue',
    // SCRUM-516: the one chat message box (therapy.composer.*) and the in-page "I need help now" (safety.help_now.*).
    'resources/js/Components/ChatComposer.vue',
    'resources/js/Components/HelpNow/HelpNowInlineButton.vue',

    // SCRUM-519/520: the organisation pages' create form, counsellor and member lists, terms dialog, browse lists,
    // dashboard header and reconciliation page (organizations.*), written translated.
    'resources/js/Pages/Organization/Partials/CreateOrganizationForm.vue',
    'resources/js/Pages/Organization/Partials/CounsellorsSection.vue',
    'resources/js/Pages/Organization/Partials/MembersSection.vue',
    'resources/js/Pages/Organization/Partials/BrowseOrganizationsSection.vue',
    'resources/js/Pages/Organization/Partials/MyAdministeredOrganizationsSection.vue',
    'resources/js/Components/CompensationCounterOfferModal.vue',
    // SCRUM-541: the proposed-terms summary (organizations.terms.summary.*, organizations.revenue_share.*).
    'resources/js/Components/CompensationTermsSummary.vue',
    'resources/js/Pages/Organization/Reconciliation.vue',
    // SCRUM-533: the reconciliation page's refunds-and-reversals cell.
    'resources/js/Components/ReconciliationRefunds.vue',
    'resources/js/Pages/Organization/Show.vue',
    'resources/js/Pages/Organization/MyOrganizations.vue',
    // SCRUM-508: the one picker for attaching cases, languages, religions, professions, topics and sessions, and its
    // "add one" dialog (ui.picker.*) -- they replace the four Profile*Section pickers, their create dialogs and
    // PreferenceItem, which were enforced here.
    'resources/js/Components/PreferencePicker.vue',
    'resources/js/Components/AddPreferenceItemModal.vue',
    // SCRUM-524: "My sessions", the guardian hub and its wards' therapies list (my_sessions.*, guardian.*).
    'resources/js/Pages/Sessions/Mine.vue',
    'resources/js/Pages/Guardian/Wards.vue',
    'resources/js/Components/WardTherapiesSection.vue',
    // SCRUM-622: the Guardian Hub's pay cards.
    'resources/js/Components/WardPayablesSection.vue',
    // SCRUM-525 (UI-16): the wording and translation pass -- the signed-in home page (home.*), the Therapies page
    // (therapies.*), the therapy page and its chat (therapy.*), a discussion's chat (discussions.*), the session card and
    // form (sessions.*), the therapy forms (therapy_forms.*), preferences (preferences.*), the journal (journal.*), the
    // urgent help chat (safety.chat.*), the invitation-link panel, and the counsellor calendar (calendar.*, SCRUM-521).
    'resources/js/Pages/Home.vue',
    'resources/js/Pages/Therapy/Show.vue',
    'resources/js/Pages/UnifiedTherapy.vue',
    'resources/js/Pages/TherapyChat.vue',
    'resources/js/Pages/Discussion/Chat.vue',
    'resources/js/Components/SessionBadge.vue',
    'resources/js/Components/SessionFormModal.vue',
    'resources/js/Components/IndividualTherapyFormModal.vue',
    'resources/js/Components/GroupTherapyFormModal.vue',
    'resources/js/Components/TherapyLinksPanel.vue',
    'resources/js/Pages/Preferences.vue',
    'resources/js/Pages/Profile/Journal.vue',
    'resources/js/Pages/Help/Chat.vue',
    'resources/js/Pages/Counsellor/Calendar.vue',
    'resources/js/Components/CalendarAgendaView.vue',
    'resources/js/Components/CalendarEvent.vue',
    'resources/js/Components/CalendarMonthView.vue',
    'resources/js/Components/CalendarWeekView.vue',
    // SCRUM-532: a counsellor's earnings and payouts history.
    'resources/js/Pages/Counsellor/Earnings.vue',
    // SCRUM-546: the organisation revenue page.
    'resources/js/Pages/Organization/Revenue.vue',
    // SCRUM-535: the person's own memberships, with the name-sharing consent.
    'resources/js/Pages/Organization/Partials/MyMembershipsSection.vue',
    // SCRUM-544 (P8-4): the organisation payout account section.
    'resources/js/Pages/Organization/Partials/PayoutAccountSection.vue',
    // SCRUM-545 (P8-5): the organisation payouts section.
    'resources/js/Pages/Organization/Partials/PayoutsSection.vue',
    // SCRUM-583 (SCRUM-560 M5): the help and support page and the shared contact form.
    'resources/js/Pages/Support.vue',
    'resources/js/Components/ContactForm.vue',
    // SCRUM-606: the therapy page's compact detail tiles and the sections rebuilt on them.
    'resources/js/Components/DetailTile.vue',
    'resources/js/Components/TherapyStats.vue',
    'resources/js/Components/TherapyDetails.vue',
    'resources/js/Components/TherapyOtherDetails.vue',
    // SCRUM-591: the amount field (text-free).
    'resources/js/Components/MoneyInput.vue',
    // SCRUM-590: the shared header, and the suspended page (now on the shared layout).
    'resources/js/Components/AppHeader.vue',
    'resources/js/Pages/Suspended.vue',
    // SCRUM-606 (follow-up): the session and topic details dialogs and the participant row.
    'resources/js/Components/SessionModal.vue',
    'resources/js/Components/TopicModal.vue',
    'resources/js/Components/ParticipantRow.vue',
]

export function rawText(vueSource) {
    const start = vueSource.indexOf('<template>')
    const end = vueSource.lastIndexOf('</template>')
    if (start === -1 || end === -1) return []

    const template = vueSource.slice(start + '<template>'.length, end)
        .replace(/<!--[\s\S]*?-->/g, ' ')
        .replace(/{{[\s\S]*?}}/g, ' ')
    const found = []
    // Static text attributes a person reads or hears.
    for (const [, , value] of template.matchAll(/\s(placeholder|title|alt|aria-label)="([^"]*[A-Za-z][^"]*)"/g)) found.push(value.trim())
    // Text between tags (quoted attribute values removed first, so a `>` inside one doesn't end the tag).
    const text = template.replace(/"[^"]*"|'[^']*'/g, '""').replace(/<[^>]*>/g, '\n')
    for (const line of text.split('\n')) {
        const trimmed = line.trim()
        if (/[A-Za-z]/.test(trimmed)) found.push(trimmed)
    }

    return found
}

function vueFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name)
        if (statSync(path).isDirectory()) return vueFiles(path)

        return name.endsWith('.vue') ? [path] : []
    })
}

const usesTranslations = (source) => /Support\/i18n['"]|<LocalizedText\b/.test(source)

describe('raw text in translated templates (warning only, outside ENFORCED)', () => {
    it('finds text nodes and readable attributes, not bindings or interpolations', () => {
        const sample = `<script setup>import { t } from '@/Support/i18n'</script>
<template>
    <div class="a > b" :title="t('x.y')">
        Hello there
        <!-- a comment -->
        <input placeholder="Type here" />
        {{ t('common.locale.label') }}
        <LocalizedText k="common.locale.label" />
    </div>
</template>`
        assert.deepEqual(rawText(sample), ['Type here', 'Hello there'])
    })

    it('reports components that use the translations but still have English typed in', (t) => {
        const warnings = []
        for (const file of vueFiles(join(ROOT, 'resources/js'))) {
            const name = relative(ROOT, file)
            const source = readFileSync(file, 'utf8')
            if (ADMIN.test(name) || ENFORCED.includes(name) || name.endsWith('Components/LocalizedText.vue') || !usesTranslations(source)) continue

            rawText(source).forEach((text) => warnings.push(`${name}: "${text}"`))
        }
        warnings.forEach((warning) => t.diagnostic(`warning: raw text ${warning}`))
    })
})

describe('raw text in moved-over templates (enforced)', () => {
    it('lists only files that exist, and no admin ones', () => {
        assert.deepEqual(ENFORCED.filter((name) => !existsSync(join(ROOT, name)) || ADMIN.test(name)), [])
    })

    it('finds no English typed into an enforced template -- put it in lang/en and use t() or <LocalizedText>', () => {
        const found = ENFORCED
            .filter((name) => existsSync(join(ROOT, name)))
            .flatMap((name) => rawText(readFileSync(join(ROOT, name), 'utf8')).map((text) => `${name}: "${text}"`))

        assert.deepEqual(found, [])
    })
})
