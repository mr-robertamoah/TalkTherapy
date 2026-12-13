<?php

// SCRUM-525 (UI-16): the "Therapies" page (/therapies, Pages/Therapy/Show.vue) -- the therapies a person counsels, their
// wards' therapies, and their own, each list saying what to do next when it is empty.
return [
    'title' => 'Therapies',
    'loading' => 'Loading therapies…',
    'more' => 'Show more',
    'individual' => 'Individual therapies',
    'group' => 'Group therapies',
    'browse' => 'Browse public therapies',
    'find_group' => 'Find a group',
    'start' => 'Start a therapy',
    'start_group' => 'Start a group',
    // "My sessions" (Pages/Sessions/Mine.vue): its empty list's next step.
    'go_to_yours' => 'Go to your therapies',
    'counsellor' => [
        'title' => 'As a counsellor',
        'empty' => 'You are not counselling any therapies yet. Clients can ask you to help, or you can offer to help with a public therapy.',
        'groups_empty' => 'You are not counselling any group therapies yet. Offer to help with a public group, or start one.',
    ],
    'wards' => [
        'title' => "Your wards' therapies",
        'empty' => 'None of your wards has a therapy yet.',
        'groups_empty' => 'None of your wards is in a group therapy yet.',
        'go' => 'Go to your wards',
        'video_consent' => 'Video consent',
    ],
    'client' => [
        'title' => 'Your therapies',
        'empty' => 'You have no therapies as a client yet. Start one, and a counsellor can take it on.',
        'groups_empty' => 'You are not in any group therapies yet. Join a public group, or start your own.',
    ],
];
