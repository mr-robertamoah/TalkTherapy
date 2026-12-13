<?php

// SCRUM-491 (TT-3.4d): text about deleting therapies and their session recordings -- on a therapy's page, the
// administrator's therapies page and report page, and what the person deleting a therapy is told.
return [
    'recordings' => [
        // Told to whoever deleted the therapy (TherapyController) when a hold keeps some recordings -- deliberately
        // neutral: it neither names a complaint nor promises a date.
        'kept_after_delete' => 'Therapy deleted. Some session recordings are being retained for a review and will be deleted automatically.',
        // The administrator's report page: recordings this open report keeps from deletion.
        'held_by_report' => 'Holding :count session recording|Holding :count session recordings',
    ],
    'delete' => [
        // Shown on the page the person deleting lands on (home) -- the old client-side alert was set on the therapy
        // page just before the redirect replaced it, so it never appeared.
        'done' => 'Therapy deleted.',
        'group_done' => 'Group therapy deleted.',
        // The therapy page, for an administrator who takes no part in it.
        'admin_action' => 'delete therapy',
        'admin_group_action' => 'delete group therapy',
        'recordings_now' => "Also delete this therapy's recordings now",
        'recordings_now_hint' => 'Deletes every session recording at once, even one kept because of an open complaint.',
    ],
    // The administrator's therapies page (Admin/Therapies.vue).
    'admin' => [
        'title' => 'Therapies',
        'intro' => 'Every individual and group therapy. Open one to look at it, or delete it.',
        'search' => 'Search by a public therapy\'s name, or a client\'s or counsellor\'s name or username',
        'empty' => 'No therapies here.',
        'types' => [
            'individual' => 'individual',
            'group' => 'group',
        ],
        'columns' => [
            'name' => 'Name',
            'people' => 'Client and counsellor',
            'owner' => 'Created by',
            'status' => 'Status',
            'created' => 'Created',
            'actions' => 'Actions',
        ],
        'client' => 'Client:',
        'counsellor' => 'Counsellor:',
        'anonymous' => 'anonymous',
        'private_name' => 'Private therapy #:id',
        'private_group_name' => 'Private group therapy #:id',
        'statuses' => [
            'pending' => 'Pending',
            'in_session' => 'In session',
            'ended' => 'Ended',
        ],
        'open' => 'Open',
        'open_label' => 'Open :name',
        'delete' => 'Delete',
        'delete_label' => 'Delete :name',
        'confirm_title' => 'Delete therapy',
        'confirm' => 'Delete ":name"? Its sessions end and it can no longer be opened.',
        'takes_part' => 'You take part in this therapy, so its recordings follow the usual rules rather than being deleted now.',
        'cancel' => 'Cancel',
        'deleted' => '":name" was deleted.',
        'delete_failed' => 'The therapy could not be deleted. Please try again.',
    ],
    // SCRUM-514: the session status bar under a therapy's title and at the top of its chat (Components/SessionStatusBar.vue).
    // :time is a length of time in the interface language ("12 min", "3 hr", "2 days").
    'status_bar' => [
        'session_region' => 'Current session',
        'discussion_region' => 'Current discussion',
        'session' => 'Session',
        'discussion' => 'Discussion',
        'starts_in' => 'Starts in :time',
        'ready' => 'Ready to start · :time left',
        'live' => 'Live · :time left',
        'over' => 'Running :time over',
        // Past its end and nobody ever started it (the scheduler fails it later).
        'missed' => 'Not started · ended :time ago',
        // Who else is on the therapy's page or chat right now. :name is as the server sends it -- an anonymous
        // person's is already the masked label.
        'online_one' => ':name is online',
        'online_count' => ':count online|:count online',
        'online_more' => '+:count',
        'nobody_online' => 'No one else is online yet',
        'menu_session' => 'More session actions',
        'menu_discussion' => 'More discussion actions',
        'actions' => [
            'open_chat' => 'Open chat',
            'join_video' => 'Join video',
            'session_details' => 'Session details',
            'discussion_details' => 'Discussion details',
            'start' => 'Start session for you',
            'end' => 'End session for you',
            'abandon' => 'Abandon session',
        ],
        // Ending is asked first (review S1): once the other person has ended it too, it is held -- billed, and final.
        'confirm_end' => [
            'title' => 'End this session for you?',
            'message' => "If the other person has already ended it, this finalises the session as held: it's billed and can't be undone. Otherwise they're asked to confirm.",
            'confirm' => 'end session for you',
        ],
    ],
];
