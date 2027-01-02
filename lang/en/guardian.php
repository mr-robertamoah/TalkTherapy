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
    ],
];
