<?php

// SCRUM-483 (TT-9.3e): the signed-in/guest layout (resources/js/Layouts/AuthenticatedLayout.vue) and what it shows on
// every page -- the nav and its menus, the notification bell, the email-verification notice, the footer and its
// Contact Us dialog, and the "create therapy" / "become counsellor" buttons. Generic shared components are in `ui`.
return [
    'nav' => [
        'become_counsellor' => 'Become counsellor',
        'user_profile' => 'User profile',
        'counsellor_profile' => 'Counsellor profile',
        // SCRUM-522: the account menu's link to a counsellor's own settings page.
        'counsellor_settings' => 'Counsellor settings',
        'therapies' => 'Therapies',
        'my_organizations' => 'My organizations',
        // SCRUM-518: the top-level links (Home, a counsellor's My dashboard and Calendar, then Requests).
        'home' => 'Home',
        'my_dashboard' => 'My dashboard',
        'calendar' => 'Calendar',
        // SCRUM-530: the account menu's link to the person's own payments.
        'payments' => 'Your payments',
        // SCRUM-524: a client's upcoming sessions, a guardian's hub, and the account-menu shortcuts to the journal and
        // "What we hold about you".
        'my_sessions' => 'My sessions',
        'my_wards' => 'My wards',
        'journal' => 'Journal',
        'your_data' => 'Your data',
        'requests' => 'Requests',
        // SCRUM-512: read out with the Requests badge -- :count is the number (or "99+").
        'requests_pending' => ':count waiting for your answer',
        // The small-screen menu button's spoken name.
        'menu' => 'Menu',
        'administrator' => 'Administrator',
        'about' => 'About',
        'log_out' => 'Log out',
        // The signed-out links (shown in capitals by their style).
        'guest_login' => 'Log in',
        'guest_register' => 'Register',
        'guest_about' => 'About',
        // SCRUM-590: the shared header (Components/AppHeader.vue) -- its navigation's name, the logo link's, and a
        // suspended account's way out.
        'label' => 'Main',
        'logo_label' => 'TalkTherapy home',
        'sign_out' => 'Sign out',
    ],
    // SCRUM-590: the first thing a keyboard reaches on every page.
    'skip_to_main' => 'Skip to main content',
    // Messages the layout pops up itself; :for_type is the therapy's kind as the server sends it.
    'alerts' => [
        'email_verified' => 'Your email is verified.',
        'email_change' => [
            'confirmed' => 'Your new email address is confirmed.',
            'waiting' => 'Confirmed. The new address becomes your email in a couple of days -- your current address has been told.',
            'invalid' => 'That link is no longer valid -- the change may have been cancelled or replaced.',
            'taken' => 'That address is now used by another account, so the change was cancelled.',
        ],
        'session_soon' => '":name" in :for_name starts in less than 30 minutes. Open it to join.',
        // A member who may not see this paid session yet gets no name (the server sends none); it opens the therapy page.
        'paid_session_soon' => 'A paid session in :for_name starts in less than 30 minutes. Open it to see the session.',
        'discussion_soon' => '":name" in :for_name starts in less than 30 minutes. Open it to join.',
        'discussion_removed' => 'You have been removed from discussion regarding :for_name (:for_type)',
        'discussion_due' => 'The discussion with name :name regarding :for_name (:for_type) is due.',
        // :status is the response as the server sends it, lower-cased.
        'discussion_response_therapy' => ':counsellor has :status your invitation to join the discussion ":for_name". Click this alert to visit the therapy.',
        'discussion_response_group' => ':counsellor has :status your invitation to join the discussion ":for_name". Click this alert to visit the group therapy.',
        'a_counsellor' => 'A counsellor',
    ],
    'notifications' => [
        'label' => 'Notifications',
        'label_unread' => 'Notifications, :count unread',
        'title' => 'Notifications',
        'mark_all' => 'Mark all as read',
        'loading' => 'Loading…',
        'failed' => "Your notifications couldn't be loaded.",
        'retry' => 'Try again',
        'empty' => 'No notifications yet.',
        'list_label' => 'Your notifications',
        'unread_prefix' => 'Unread: ',
        'as_counsellor' => 'As counsellor',
        'opens_message' => 'Opens the message',
        'mark_one_label' => "Mark ':title' as read",
        'mark_one_title' => 'Mark as read',
        'show_more' => 'Show more',
    ],
    'email_notice' => [
        'label' => 'Email verification',
        'add_email' => "Add an email to your account so you don't miss session reminders, can reset your password if you forget it, and can start a therapy.",
        // Around the address, shown in bold.
        'verify_start' => 'Please verify',
        'verify_end' => "so you don't miss session reminders and can start a therapy.",
        'link_sent' => "We've sent you a new link.",
        'throttled' => 'Please wait a minute before asking for another link.',
        'add_email_button' => 'Add an email',
        'sending' => 'Sending…',
        'send_link' => 'Send the link',
        'not_now' => 'Not now',
    ],
    // SCRUM-561: on every page while payments are simulated on this server (a testing server). Not dismissible.
    'payments_simulated' => [
        'label' => 'Testing: payments are off',
        'title' => 'Testing: payments are off.',
        'body' => "Nothing is charged and no money is paid out. Prices, receipts, invoices, earnings and payouts are only simulated. Don't enter real card or bank details.",
    ],
    'footer' => [
        'tagline' => 'Connecting individuals with verified mental health professionals for secure, accessible therapy sessions. Your journey to mental wellness starts here.',
        'quick_links' => 'Quick links',
        'home' => 'Home',
        'about' => 'About',
        'find_therapy' => 'Find therapy',
        'get_started' => 'Get started',
        'support' => 'Support',
        'help_center' => 'Help and support',
        'privacy' => 'Privacy',
        'terms' => 'Terms of service',
        'contact_us' => 'Contact us',
        'copyright' => '© :year TalkTherapy. All rights reserved.',
    ],
    // The footer's Contact Us dialog (ContactUsModal). The type options themselves (GENERAL, HELP...) are the values sent.
    'contact' => [
        'title' => 'Contact us',
        'type' => 'Type',
        // SCRUM-580: each type's name (the admin inbox; the form from SCRUM-583).
        'types' => [
            'HELP' => 'Problem using TalkTherapy',
            'GENERAL' => 'General question',
            'SUGGESTION' => 'Suggestion',
            'SPONSORSHIP' => 'Sponsorship or partnership',
        ],
        // SCRUM-583: keyed by the type's value, like `types`. HELP isn't for a crisis -- it points to "I need help now".
        'type_hints' => [
            'GENERAL' => 'A question about TalkTherapy or how it works.',
            'HELP' => 'Something isn\'t working, or you can\'t find how to do something. If you need to talk to someone now, use "I need help now" instead.',
            'SUGGESTION' => 'An idea that would make TalkTherapy better.',
            'SPONSORSHIP' => 'You or your organisation would like to support or work with TalkTherapy.',
        ],
        'name' => 'Name',
        'email' => 'Email',
        'organisation' => 'Organisation (optional)',
        // SCRUM-583: called "Message" here and in its validation errors (CreateContactRequest::attributes).
        'content' => 'Message',
        'content_hint' => 'Tell us as much as you can, so we can help the first time.',
        'send' => 'Send',
        'sent' => 'Your message to us has successfully been sent.',
        'expired' => 'This page has been open too long to send from. Your message is still here: copy it, reload the page and send it again.',
        'too_many' => 'You have sent several messages in a short time. Please wait a little before sending another.',
        // SCRUM-583 (SCRUM-560 M5): the shared form (ContactForm.vue) -- in the dialog and on the /support page.
        // "We reply to ... change it on [your profile]."
        'account_note' => 'We reply to the email on your account. To use a different address, change it on',
        'account_no_email' => 'Your account has no email address, so we can\'t email you a reply. Add one on',
        'account_profile' => 'your profile',
        // SCRUM-590: a suspended account can write to us, but can't open its profile.
        'account_note_suspended' => 'We reply to the email on your account.',
        'account_no_email_suspended' => "Your account has no email address, so we can't email you a reply. Say in your message how we can reach you.",
        'account_no_email_short' => 'None',
        'about_item' => 'About',
        'about_therapy' => 'Your therapy: :name',
        'about_group' => 'Your group therapy: :name',
        'about_session' => 'Your session: :name',
        'about_remove' => 'Remove',
        'about_removed' => 'This message won\'t say which therapy or session it is about.',
        'about_anonymous' => 'You take part in that therapy anonymously, so this message isn\'t linked to it: our team would see your account next to it. The message itself is still sent from your account.',
        'sent_title' => 'Message sent',
        'sent_body' => 'Thank you. Your reference is :reference. Keep it if you write to us about this again.',
        'send_another' => 'Send another message',
        'failed' => 'Your message could not be sent. Please try again in a little while.',
        // An error that asks people to contact support gets this link (Alert.vue, useContactSupport).
        'support_link' => 'Contact support',
    ],
    'create_therapy' => [
        'button' => 'Create therapy',
        'question' => 'Which kind of therapy are you looking for?',
        'individual' => 'Individual therapy',
        'group' => 'Group therapy',
    ],
    'become_counsellor' => [
        'button' => 'become',
        'verify_link' => 'verify counsellor account',
        'certified' => 'certified counsellor',
        'verified' => 'verified counsellor',
        'title' => 'Become Counsellor',
        'adult_notice' => 'You must be an adult (above 18 years), hence, make sure you update your date of birth before you continue with this registration.',
        'sending' => 'getting you registered',
        'name' => 'Name',
        'name_optional_hint' => 'if you leave this out, the name will be constructed from your information from your user profile.',
        'name_required_hint' => 'This field is required because you have not set the names on your user profile.',
        'about' => 'About',
        'about_hint' => 'What a potential patient should know about you',
        'submit' => 'register',
        'created' => 'Your counsellor account has been created successfully. Get the account verified.',
    ],
];
