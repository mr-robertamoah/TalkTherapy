<?php

// SCRUM-521 (UI-12): the counsellor calendar (Pages/Counsellor/Calendar.vue and its week, month and phone agenda
// views), and the therapy page's message when a calendar link points at a session that can't be opened.
return [
    'title' => 'My Calendar',
    'loading' => 'loading your calendar...',
    'load_failed' => 'Could not load your calendar. Please try again shortly.',
    'empty' => 'no sessions in this range',
    'no_sessions_day' => 'no sessions',
    'today_marker' => 'today',

    'nav' => [
        'label' => 'Calendar range',
        'previous_week' => 'Previous week',
        'next_week' => 'Next week',
        'previous_month' => 'Previous month',
        'next_month' => 'Next month',
        'today' => 'today',
    ],

    'views' => [
        'label' => 'View',
        'week' => 'week',
        'month' => 'month',
    ],

    'filters' => [
        'type' => 'Session type',
        'type_all' => 'all sessions',
        'type_individual' => 'individual',
        'type_group' => 'group',
        'time' => 'When',
        'time_all' => 'upcoming & past',
        'time_upcoming' => 'upcoming',
        'time_past' => 'past',
    ],

    'event' => [
        'individual' => 'individual',
        'group' => 'group',
        // The spoken name of an event's button: when, which session, which therapy, its kind and status.
        'label' => ':time, :name, :therapy (:type, :status). Open session',
    ],

    'status' => [
        'pending' => 'pending',
        'in_session' => 'in session',
        'in_session_confirmation' => 'in session confirmation',
        'held' => 'held',
        'held_confirmation' => 'held confirmation',
        'failed' => 'failed',
        'abandoned' => 'abandoned',
    ],

    'linked_session_unavailable' => 'That session could not be opened. It may have been removed, or you may no longer have access to it.',
];
