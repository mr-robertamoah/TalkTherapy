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
        // SCRUM-538: the shared confirmation's title and one sentence.
        'confirm_title' => 'Delete this therapy?',
        'confirm' => '":name" is deleted: its sessions end and it can no longer be opened. You can\'t undo this.',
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
    // SCRUM-516: the message box at the bottom of every chat -- therapy, group and discussion (Components/ChatComposer.vue).
    'composer' => [
        'label' => 'Message',
        'placeholder' => 'Write a message',
        // The hint under the box, for the person's Enter setting (Preferences > Chat, SCRUM-516 follow-up). :key is Ctrl
        // or Cmd.
        'keyboard_hint' => 'Enter to send · Shift+Enter for a new line',
        'keyboard_hint_newline' => 'Enter for a new line · :key+Enter to send',
        'send' => 'Send message',
        'attach' => 'Attach a photo, picture or voice note',
        'attach_title' => 'Attach',
        'camera' => 'Take a photo',
        'voice' => 'Record a voice note',
        'file' => 'Choose a picture',
        'replying' => 'Replying to this message',
        'cancel_reply' => 'Cancel reply',
        'editing' => 'Editing your message',
        'cancel_edit' => 'Cancel editing',
        'read_only' => "You can't send messages here right now.",
        // The button on each message that opens its actions (reply, edit, delete...) -- the keyboard's way to them.
        'message_options' => 'Message options',
    ],
    // SCRUM-516: the chat's own controls around the messages (Components/TherapyComponent.vue).
    'chat' => [
        'load_older' => 'Load older messages',
        'new_messages' => 'Go to the newest messages',
        'more_items' => 'Show more',
    ],
    // SCRUM-515: the therapy page's header (status, main actions, the "More" menu) and its sections, for individual
    // and group therapies alike.
    'page' => [
        'created' => 'Created :time',
        'group' => 'Group therapy',
        'status' => [
            'active' => 'Active',
            'paused' => 'Paused',
            'waiting' => 'Waiting for a counsellor',
            'ended' => 'Ended',
        ],
        'payment' => [
            'paid' => 'Paid',
            'free' => 'Free',
        ],
        'ended_note' => 'This therapy has ended, so no new sessions can be held. You can still read its history.',
        'group_ended_note' => 'This group therapy has ended, so no new sessions can be held. You can still read its history.',
        'actions' => [
            'open_chat' => 'Open chat',
            'create_session' => 'Create session',
            'propose_time' => 'Propose a time',
            'request_counsellor' => 'Request a counsellor',
            'offer_help' => 'Offer to help',
            'join_group' => 'Join group',
            'more' => 'More',
            'more_label' => 'More therapy actions',
            'create_discussion' => 'Create discussion',
            'update' => 'Edit therapy',
            'update_group' => 'Edit group therapy',
            'report' => 'Make a report',
            'end' => 'End therapy',
            'end_group' => 'End group therapy',
            'leave' => 'Leave group',
            'delete' => 'Delete therapy',
            'delete_group' => 'Delete group therapy',
        ],
        'sessions' => [
            'title' => 'Upcoming and recent sessions',
            'empty' => 'No sessions yet.',
        ],
        'topics' => [
            'title' => 'Topics',
            'empty' => 'No topics yet.',
        ],
        'discussions' => [
            'title' => 'Discussions',
            'empty' => 'No discussions yet.',
            'loading' => 'Getting discussions…',
            'more' => 'Show more discussions',
        ],
        'sections' => [
            'title' => 'About this therapy',
            'group_title' => 'About this group',
            'story' => 'Background story',
            'about' => 'About',
            'participants' => 'Participants',
            'details' => 'Details',
            'payment' => 'Payment',
            'video_consent' => 'Video consent',
            'other_details' => 'Other details',
            'stats' => 'Stats',
            'chat_history' => 'Chat history',
        ],
        'member_leave_hint' => 'To leave, use "More" at the top of the page.',
        // The confirmations behind "More" (DeleteTherapyAction: unfinished sessions end, recordings are deleted -- one
        // under an open complaint is kept for a short while -- and the therapy is gone for its people).
        'delete_dialog' => [
            'title' => 'Delete this therapy?',
            'group_title' => 'Delete this group therapy?',
            'message' => "Its sessions that haven't finished end, its session recordings are deleted (one may be kept for a short while if a complaint needs it), and no one can open it again. You can't undo this.",
        ],
        'leave_dialog' => [
            'title' => 'Leave this group therapy?',
            'message' => 'You are about to leave :name.',
            'history' => "Your earlier messages stay in the group's history.",
            'history_public' => 'You can still read it, as this group is public.',
            'history_private' => 'You will no longer be able to read it.',
            'refund' => 'Nothing is refunded automatically. If you paid, you can still request a refund as usual.',
            'rejoin' => "You can join again later, following the group's usual joining rules.",
        ],
    ],
];
