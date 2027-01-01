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
];
