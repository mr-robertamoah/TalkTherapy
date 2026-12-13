<?php

// SCRUM-524: "My sessions" (/my-sessions) -- a client's upcoming sessions across all their therapies and groups.
return [
    'title' => 'My sessions',
    'intro' => 'Your upcoming sessions in every therapy and group you take part in, earliest first. Open one to go to its therapy, or join it when it is due.',
    'empty' => 'You have no upcoming sessions. When a session is booked in one of your therapies or groups, it shows here.',
    // :shown and :total are numbers.
    'more' => 'Showing the next :shown of :total sessions. Open a therapy to see the rest of its sessions.',
    'day' => [
        'today' => 'Today',
        'tomorrow' => 'Tomorrow',
    ],
    'kind' => [
        'individual' => 'Therapy',
        'group' => 'Group',
    ],
    // A session's times, e.g. "10:00 – 11:00".
    'time_range' => ':start – :end',
    'in_person' => 'In person',
    'payment_needed' => 'Session (payment needed to see the details)',
    'phase' => [
        'live' => 'Live now',
        'ready' => 'Ready to start',
        'over' => 'Running over',
    ],
    'join' => 'Join',
    'open' => 'Open',
    // Read out on the Join / Open links; :name is the session's name.
    'join_label' => 'Join :name',
    'open_label' => 'Open :name',
];
