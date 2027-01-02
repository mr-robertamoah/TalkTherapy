<?php

// SCRUM-524: the guardian hub (/guardian/wards) -- what a guardian answers, their wards' therapies, their guardianships.
return [
    'hub' => [
        'title' => 'My wards',
        'intro' => 'Everything you do as a guardian, in one place: requests waiting for your answer, your wards\' therapies, and your guardianships. You see the same as before -- never what is said in a therapy.',
    ],
    'approvals' => [
        'title' => 'Waiting for your answer',
        'empty' => 'Nothing is waiting for your answer.',
        // :count is a number.
        'more' => 'And :count more in Requests.',
    ],
    'therapies' => [
        'title' => 'Your wards\' therapies',
        'individual' => 'Therapies',
        'groups' => 'Groups',
        'loading' => 'Loading…',
        'load_failed' => 'These couldn\'t be loaded.',
        'try_again' => 'Try again',
        'load_more' => 'Show more',
        'empty_individual' => 'Your wards have no therapies.',
        'empty_groups' => 'Your wards are in no groups.',
        'video_consent' => 'Video consent',
        // Read out on a group's video consent button; :name is the group's name.
        'video_consent_label' => 'Video consent for :name',
        // SCRUM-610: a group the ward joined as a member -- listed, but the guardian can't open it.
        'members_only' => 'Your ward is a member of this group. Only its own members can open it.',
    ],
    // SCRUM-622 (SCRUM-593 M4): paying for a minor ward's therapy, group place or session from the Guardian Hub.
    'pay' => [
        // :name is the ward's first name.
        'title' => 'Pay for :name',
        'intro' => ':name\'s therapies, group places and sessions that are waiting to be paid for. Paying gives :name the same access as if they had paid, and they can see that you paid.',
        'loading' => 'Loading…',
        'load_failed' => 'What there is to pay for couldn\'t be loaded.',
        'try_again' => 'Try again',
        'empty' => 'Nothing to pay for right now.',
        'individual' => 'One-to-one therapy',
        'group' => 'Group',
        'per_therapy' => 'Paid once for the whole therapy',
        'per_session' => 'Paid per session',
        'online' => 'Online',
        'in_person' => 'In person',
        'pay' => 'Pay',
        // Read out on a card's Pay button; :what is the card's label, :name the ward's first name.
        'pay_label' => 'Pay for :what for :name',
        'failed' => 'Your payment couldn\'t be started. Please try again later.',
        // SCRUM-624 (SCRUM-593 M6): a minor asks their guardians to pay for their place (AskGuardianToPay.vue,
        // AskGuardiansToPayAction, WardAskedGuardianToPayNotification).
        'ask' => [
            'button' => 'Ask a guardian to pay',
            'asking' => 'Asking…',
            'asked' => 'Asked your guardian',
            'sent' => 'Your guardian has been asked. They can pay from their own account, and you will be told when they do.',
            'already_asked' => 'You asked your guardian in the last day. They can pay from their own account, and you will be told when they do.',
            'failed' => 'Your guardian couldn\'t be asked right now. Please try again later.',
            'not_yours' => 'You can\'t ask for this to be paid for.',
            'no_guardian' => 'You have no parent or guardian on your account who can pay for you.',
            'none_can_pay' => 'Your guardian can\'t pay for this right now.',
            'already_paid' => 'This has already been paid for.',
            'simulated' => 'Payments are off while we test, so there is nothing for your guardian to pay. Press Continue instead.',
            'too_many' => 'You have asked your guardian about a few things today. They can see everything waiting to be paid for in their Guardian Hub.',
            // To the guardian. :name is the ward's name, :label what the place is (an email never names the counsellor).
            'mail_subject' => ':name asked you to pay for their place',
            'mail_intro' => ':name asked you to pay for their place: :label.',
            'mail_where' => 'You can see the price and pay from your Guardian Hub. Nothing is paid until you choose to pay.',
            'mail_action' => 'Open the Guardian Hub',
            'center_title' => ':name asked you to pay for their place',
            'center_body' => ':label. You can pay from your Guardian Hub.',
            'center_title_former' => 'A request to pay for a place',
            'center_body_former' => 'You are no longer this person\'s guardian on TalkTherapy, so there is nothing to pay from here.',
            'a_ward' => 'Your ward',
            // A session's place: :label is the therapy or group, :session its kind and date.
            'session' => ':label, :session (:mode)',
            'online' => 'online',
            'in_person' => 'in person',
        ],
    ],
];
