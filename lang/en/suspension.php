<?php

// SCRUM-590: the page a suspended account is sent to (resources/js/Pages/Suspended.vue) -- why, until when, the appeal,
// and what still works. Its urgent-help line is safety.suspended_page.urgent (crisis wording lives in safety.php).
return [
    'page' => [
        'title' => 'Suspended',
        'heading_account' => 'Your account is suspended',
        'heading_counsellor' => 'Your counsellor role is suspended',
        'intro_account' => "Following a review, you can't use TalkTherapy while this suspension lasts.",
        'intro_counsellor' => "Following a review, you can't work as a counsellor while this suspension lasts. You can still use TalkTherapy as a client.",
        'ends' => 'Ends',
        'ends_when_lifted' => 'When an administrator lifts it',
        'reason' => 'Reason',
        'appeal_heading' => 'Appeal',
        'appeal_intro' => 'You can appeal once. An administrator who did not apply the suspension will read it, and you will be emailed the decision.',
        'appeal_label' => 'Why should the suspension be lifted?',
        'appeal_hint' => 'At least 20 characters.',
        'appeal_send' => 'Send appeal',
        'appeal_sent' => 'Your appeal was sent on :date. You will be emailed the decision.',
        'appeal_upheld' => 'Your appeal was reviewed and the suspension stays in place.',
        'payouts_on_hold' => 'Your payouts are on hold until the suspension ends. Nothing you have earned is lost.',
        'no_deleting' => "You can't delete your account while you are suspended.",
        'privacy_start' => 'Read how suspensions work in our',
        'privacy_link' => 'privacy page',
        // SCRUM-590 (the user's decision): a suspended account can reach Help and support and send a message.
        'support_start' => 'Questions about this suspension? Write to us from',
        'support_link' => 'Help and support',
        'continue' => 'Continue to TalkTherapy',
    ],
];
